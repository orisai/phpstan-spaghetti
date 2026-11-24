<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Typing;

use PhpParser\Node;
use PhpParser\Node\Expr\Include_;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\Stmt;
use PhpParser\NodeVisitorAbstract;
use function array_splice;
use function array_values;
use function count;

final class SeedVisitor extends NodeVisitorAbstract
{

	public const SyntheticAttribute = 'orisai.spaghetti.synthetic';

	public const IncludeAttribute = 'orisai.spaghetti.include';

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
		if (
			!$node instanceof Stmt\Expression
			|| !$node->expr instanceof Include_
			|| $node->getAttribute(self::SyntheticAttribute) === true
		) {
			return null;
		}

		$line = $node->getEndLine();
		$include = $node->expr;

		return [
			$node,
			$this->call(Seed::Leave, $line, $include),
			$this->maybe(Seed::LeaveMaybe, $line, $include),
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
				array_splice($stmts, $first, 0, [
					$this->call(Seed::Enter, $line, null),
					$this->maybe(Seed::EnterMaybe, $line, null),
				]);

				return $stmts;
			}
		}

		return $stmts;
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
