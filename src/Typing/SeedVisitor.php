<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Typing;

use PhpParser\Comment\Doc;
use PhpParser\Node;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp;
use PhpParser\Node\Expr\AssignRef;
use PhpParser\Node\Expr\Include_;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeVisitorAbstract;
use function array_splice;
use function array_values;
use function count;
use function is_string;
use function preg_match;
use function preg_match_all;

final class SeedVisitor extends NodeVisitorAbstract
{

	public const SyntheticAttribute = 'orisai.spaghetti.synthetic';

	public const IncludeAttribute = 'orisai.spaghetti.include';

	public const HeaderAttribute = 'orisai.spaghetti.header';

	public const AssignedAttribute = 'orisai.spaghetti.assigned';

	/**
	 * @param array<Node> $nodes
	 * @return array<Node>|null
	 */
	public function beforeTraverse(array $nodes): ?array
	{
		$namespace = null;
		foreach ($nodes as $node) {
			if ($node instanceof Stmt\Namespace_) {
				$namespace = $node;

				break;
			}
		}

		if ($namespace !== null) {
			$namespace->stmts = $this->seedScript($namespace->stmts);

			return null;
		}

		/** @var list<Stmt> $nodes */
		return $this->seedScript($nodes);
	}

	/**
	 * @return array<Node>|null
	 */
	public function leaveNode(Node $node): ?array
	{
		if (!$node instanceof Stmt\Expression || $node->getAttribute(self::SyntheticAttribute) === true) {
			return null;
		}

		$include = $node->expr;
		if ($include instanceof Assign && $include->expr instanceof Include_) {
			if ($include->var instanceof Variable && is_string($include->var->name)) {
				$include->expr->setAttribute(self::AssignedAttribute, $include->var->name);
			}

			$include = $include->expr;
		}

		if (!$include instanceof Include_) {
			return null;
		}

		$line = $node->getEndLine();

		return [
			$node,
			$this->call(Seed::Leave, $line, $include),
			$this->maybe(Seed::LeaveMaybe, $line, $include),
			$this->call(Seed::LeaveFlags, $line, $include),
		];
	}

	/**
	 * @param array<Stmt> $stmts
	 * @return array<Stmt>
	 */
	private function seedScript(array $stmts): array
	{
		$stmts = array_values($stmts);
		$first = null;
		foreach ($stmts as $i => $stmt) {
			if ($stmt instanceof Stmt\Declare_ || $stmt instanceof Stmt\Nop || $stmt instanceof Stmt\InlineHTML) {
				continue;
			}

			if ($first === null) {
				$first = $i;
			}

			if (!$this->isDeclaration($stmt)) {
				$line = $stmts[$first]->getStartLine();
				$last = $stmts[count($stmts) - 1];
				$stmts[] = $this->call(Seed::End, $last->getEndLine(), null);
				$seeds = [
					$this->call(Seed::Enter, $line, null),
					$this->maybe(Seed::EnterMaybe, $line, null),
				];
				$header = $this->takeHeader($stmts[$first]);
				if ($header !== null) {
					$seeds = [$header, ...$seeds];
				}

				array_splice($stmts, $first, 0, $seeds);

				return $stmts;
			}
		}

		return $stmts;
	}

	private function takeHeader(Stmt $first): ?Stmt\Expression
	{
		// The header is applied before the sites' types, which may narrow it, so its doc comments move off the first
		// statement; a doc a statement's @var may describe by itself stays, an assignment's when it names what is assigned.
		if ($first instanceof Stmt\Foreach_ || $first instanceof Stmt\Static_ || $first instanceof Stmt\Global_) {
			return null;
		}

		$assigned = self::assignedNames($first);
		$kept = [];
		$moved = [];
		foreach ($first->getComments() as $comment) {
			if (
				!$comment instanceof Doc
				|| preg_match_all(
					'~@(?:phpstan-|psalm-)?var\s([^\n]*)~',
					$comment->getText(),
					$tags,
				) === 0
			) {
				$kept[] = $comment;
			} elseif ($assigned !== null && $this->describesAssigned($tags[1], $assigned)) {
				$kept[] = $comment;
				$first->setAttribute(self::HeaderAttribute, true);
			} else {
				$moved[] = $comment;
			}
		}

		if ($moved === []) {
			return null;
		}

		$first->setAttribute('comments', $kept);
		$line = $moved[0]->getStartLine();
		$attributes = [
			'startLine' => $line,
			'endLine' => $moved[count($moved) - 1]->getEndLine(),
			'comments' => $moved,
			self::HeaderAttribute => true,
		];

		return new Stmt\Expression(
			new StaticCall(new FullyQualified(Seed::class, $attributes), Seed::Header, [], $attributes),
			$attributes,
		);
	}

	/**
	 * @return array<string, true>|null
	 */
	public static function assignedNames(Stmt $stmt): ?array
	{
		if (
			!$stmt instanceof Stmt\Expression
			|| (!$stmt->expr instanceof Assign && !$stmt->expr instanceof AssignRef && !$stmt->expr instanceof AssignOp)
		) {
			return null;
		}

		$names = [];
		foreach ((new NodeFinder())->findInstanceOf([$stmt->expr->var], Variable::class) as $variable) {
			if (is_string($variable->name)) {
				$names[$variable->name] = true;
			}
		}

		return $names;
	}

	/**
	 * @param array<string> $tags
	 * @param array<string, true> $assigned
	 */
	private function describesAssigned(array $tags, array $assigned): bool
	{
		foreach ($tags as $tag) {
			if (preg_match('~\$(\w+)~', $tag, $match) !== 1 || isset($assigned[$match[1]])) {
				return true;
			}
		}

		return false;
	}

	private function isDeclaration(Stmt $stmt): bool
	{
		return $stmt instanceof Stmt\ClassLike
			|| $stmt instanceof Stmt\Function_
			|| $stmt instanceof Stmt\Use_
			|| $stmt instanceof Stmt\GroupUse
			|| $stmt instanceof Stmt\Const_
			|| $stmt instanceof Stmt\HaltCompiler;
	}

	private function call(string $method, int $line, ?Include_ $include): Stmt\Expression
	{
		$attributes = $this->attributes($line, $include);

		return new Stmt\Expression(
			new StaticCall(new FullyQualified(Seed::class, $attributes), $method, [], $attributes),
			$attributes,
		);
	}

	private function maybe(string $method, int $line, ?Include_ $include): Stmt\If_
	{
		$attributes = $this->attributes($line, $include);

		return new Stmt\If_(
			new StaticCall(new FullyQualified(Seed::class, $attributes), Seed::Maybe, [], $attributes),
			['stmts' => [$this->call($method, $line, $include)]],
			$attributes,
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function attributes(int $line, ?Include_ $include): array
	{
		return [
			'startLine' => $line,
			'endLine' => $line,
			self::SyntheticAttribute => true,
			self::IncludeAttribute => $include,
		];
	}

}
