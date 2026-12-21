<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Typing;

use OriPhpstan\Spaghetti\Seam\Effects\FileFlow;
use OriPhpstan\Spaghetti\Seam\Effects\Selection;
use PhpParser\Comment\Doc;
use PhpParser\Node;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\Include_;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\CloningVisitor;
use PhpParser\NodeVisitorAbstract;
use PHPStan\Php\PhpVersion;
use function array_slice;
use function array_splice;
use function array_values;
use function count;
use function explode;
use function in_array;
use function is_string;
use function preg_match;
use function preg_match_all;

final class SeedVisitor extends NodeVisitorAbstract
{

	public const SyntheticAttribute = 'orisai.spaghetti.synthetic';

	public const IncludeAttribute = 'orisai.spaghetti.include';

	public const HeaderAttribute = 'orisai.spaghetti.header';

	public const AssignedAttribute = 'orisai.spaghetti.assigned';

	private PhpVersion $phpVersion;

	public function __construct(PhpVersion $phpVersion)
	{
		$this->phpVersion = $phpVersion;
	}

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
	 * @param array<Node> $nodes
	 * @return array<Node>|null
	 */
	public function afterTraverse(array $nodes): ?array
	{
		foreach ($nodes as $node) {
			if ($node instanceof Stmt\Namespace_) {
				$node->stmts = self::importFirst($node->stmts);

				return null;
			}
		}

		/** @var list<Stmt> $nodes */
		return self::importFirst($nodes);
	}

	/**
	 * Repeats the imports after a leading include before its markers, in an empty declare block, for PHPStan's PHPDoc
	 * name scope; after PHP-Parser's name resolution, which would reject the repetition.
	 *
	 * @param array<Stmt> $stmts
	 * @return array<Stmt>
	 */
	private static function importFirst(array $stmts): array
	{
		$stmts = array_values($stmts);
		$first = null;
		$imports = [];
		foreach ($stmts as $i => $stmt) {
			if ($stmt instanceof Stmt\Use_ || $stmt instanceof Stmt\GroupUse) {
				if ($first !== null) {
					$imports[] = $stmt;
				}

				continue;
			}

			if (
				$stmt->getAttribute(self::SyntheticAttribute) === true
				|| $stmt->getAttribute(self::HeaderAttribute) === true
			) {
				$first ??= $i;

				continue;
			}

			if (
				!$stmt instanceof Stmt\Declare_
				&& !$stmt instanceof Stmt\Nop
				&& !$stmt instanceof Stmt\InlineHTML
				&& !($stmt instanceof Stmt\Expression && $stmt->expr instanceof Include_)
			) {
				break;
			}
		}

		if ($first === null || $imports === []) {
			return $stmts;
		}

		$anchor = $stmts[$first]->getStartTokenPos();
		$line = $stmts[$first]->getStartLine();
		// In an empty declare block, which PHPStan's check of the names a file imports does not look into.
		/** @var list<Stmt> $imports */
		$imports = (new NodeTraverser(new CloningVisitor()))->traverse($imports);
		$copies = new Stmt\Declare_([], $imports);
		self::synthesize($copies, $line, $anchor);
		array_splice($stmts, $first, 0, [$copies]);

		return $stmts;
	}

	private static function synthesize(Node $node, int $line, int $anchor): void
	{
		foreach ((new NodeFinder())->find([$node], static fn (): bool => true) as $inner) {
			foreach (self::positions($line, $line, $anchor) as $name => $value) {
				$inner->setAttribute($name, $value);
			}

			$inner->setAttribute(self::SyntheticAttribute, true);
			$inner->setAttribute('comments', []);
		}
	}

	/**
	 * @return array<Node>|null
	 */
	public function leaveNode(Node $node): ?array
	{
		if (!$node instanceof Stmt\Expression) {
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
		$anchor = $node->getEndTokenPos() + 1;

		return [
			$node,
			$this->call(Seed::Leave, $line, $anchor, $include),
			$this->call(Seed::LeaveMaybe, $line, $anchor, $include),
			$this->call(Seed::LeaveFlags, $line, $anchor, $include),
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
			// Before a marker, PHPStan's PHPDoc name scope of the file would lose the imports that follow it.
			if (
				$stmt instanceof Stmt\Declare_
				|| $stmt instanceof Stmt\Nop
				|| $stmt instanceof Stmt\InlineHTML
				|| $stmt instanceof Stmt\Use_
				|| $stmt instanceof Stmt\GroupUse
			) {
				continue;
			}

			if ($first === null) {
				$first = $i;
			}

			if (!$this->isDeclaration($stmt)) {
				$header = self::header($stmts);
				$outputs = $header !== null ? self::declaredOutputs($header[0]) : [];

				$optionals = $header !== null ? OptionalDefaults::declaredIn($header[0]) : [];
				if ($optionals !== []) {
					$stmts = OptionalDefaults::mark($stmts, $optionals);
				}

				$line = $stmts[$first]->getStartLine();
				$last = $stmts[count($stmts) - 1];
				$stmts[] = $this->call(Seed::End, $last->getEndLine(), $last->getEndTokenPos() + 1, null);
				$comments = $stmts[$first]->getComments();
				$anchor = $comments !== [] ? $comments[0]->getStartTokenPos() : $stmts[$first]->getStartTokenPos();
				$header = $this->takeHeader($stmts[$first]);
				if ($header !== null) {
					$anchor = $header->getStartTokenPos();
				}

				$enter = $this->call(Seed::Enter, $line, $anchor, null);
				$seeds = [
					$enter,
					$this->call(Seed::EnterMaybe, $line, $anchor, null),
				];
				if ($header !== null) {
					$seeds = [$header, ...$seeds];
				}

				array_splice($stmts, $first, 0, $seeds);
				$enter->setAttribute(
					FileFlow::Attribute,
					new FileFlow(array_values(array_slice($stmts, 0, -1)), $outputs, $this->phpVersion->getVersionId()),
				);

				return $stmts;
			}
		}

		return $stmts;
	}

	/**
	 * @return array<string, true>
	 */
	private static function declaredOutputs(string $header): array
	{
		preg_match_all('~@orisai-spaghetti-var-out\s[^\n]*?\$(\w+)~', $header, $matches);
		$names = [];
		foreach ($matches[1] as $name) {
			$names[$name] = true;
		}

		return $names;
	}

	private function takeHeader(Stmt $first): ?Stmt\Nop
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
					'~@(?:(?:phpstan-|psalm-)?var|orisai-spaghetti-var-(?:out|optional))\s([^\n]*)~',
					$comment->getText(),
					$tags,
				) === 0
			) {
				$kept[] = $comment;
			} elseif ($assigned !== null && $this->describesAssigned($tags[1], $assigned)) {
				[$own, $header] = $this->split($comment, $assigned);
				if ($own !== null) {
					$kept[] = $own;
					$first->setAttribute(self::HeaderAttribute, true);
				}

				if ($header !== null) {
					$moved[] = $header;
				}
			} else {
				$moved[] = $comment;
			}
		}

		if ($moved === []) {
			return null;
		}

		$first->setAttribute('comments', $kept);
		$attributes = self::positions(
			$moved[0]->getStartLine(),
			$moved[count($moved) - 1]->getEndLine(),
			$moved[count($moved) - 1]->getEndTokenPos() + 1,
		) + [self::HeaderAttribute => true];

		// An empty statement with the doc comments: PHPStan applies their @var tags as a file-level PHPDoc.
		return new Stmt\Nop(['comments' => $moved] + $attributes);
	}

	/**
	 * @param array<Node> $nodes
	 * @return array{string, int, array<string, true>}|null
	 */
	public static function header(array $nodes): ?array
	{
		foreach ($nodes as $node) {
			if ($node instanceof Stmt\Namespace_) {
				return self::header($node->stmts);
			}

			if ($node->getAttribute(self::SyntheticAttribute) === true) {
				continue;
			}

			$doc = null;
			foreach ($node->getComments() as $comment) {
				if ($comment instanceof Doc) {
					$doc = $comment;
				}
			}

			if ($doc !== null) {
				return [$doc->getText(), $doc->getStartLine(), $node instanceof Stmt ? self::assignedNames(
					$node,
				) ?? [] : []];
			}

			if (
				!$node instanceof Stmt\Declare_
				&& !$node instanceof Stmt\InlineHTML
				&& !$node instanceof Stmt\Use_
				&& !$node instanceof Stmt\GroupUse
			) {
				return null;
			}
		}

		return null;
	}

	/**
	 * @return array<string, true>|null
	 */
	public static function assignedNames(Stmt $stmt): ?array
	{
		return Selection::assignedAsHeaderPlacement($stmt);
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

	/**
	 * Splits a doc into the `@var` tags describing what the statement assigns and the rest, the header; each keeps the
	 * doc's lines in place. A doc whose tags cannot be told apart by line stays whole with the statement.
	 *
	 * @param array<string, true> $assigned
	 * @return array{Doc|null, Doc|null} the assignment's doc and the header's
	 */
	private function split(Doc $doc, array $assigned): array
	{
		$lines = explode("\n", $doc->getText());
		$last = count($lines) - 1;
		$blocks = [];
		$block = null;
		foreach ($lines as $i => $line) {
			if (preg_match('~^\s*(?:/\*\*)?\s*\*?\s*@([\w-]+)\s?([^\n]*)~', $line, $match) === 1) {
				if ($i === 0 || $i === $last) {
					return [$doc, null];
				}

				$block = count($blocks);
				$blocks[] = preg_match('~^(?:phpstan-|psalm-)?var$~', $match[1]) === 1
					&& $this->describesAssigned([$match[2]], $assigned);
			}

			$lines[$i] = [$line, $i === 0 || $i === $last ? null : $block];
		}

		if (!in_array(false, $blocks, true)) {
			return [$doc, null];
		}

		if (!in_array(true, $blocks, true)) {
			return [null, $doc];
		}

		$texts = ['', ''];
		foreach ($lines as $i => [$line, $in]) {
			foreach ([0, 1] as $part) {
				$keep = $in === null
					? $i === 0 || $i === $last || $part === 1
					: $blocks[$in] === ($part === 0);
				$texts[$part] .= ($i > 0 ? "\n" : '') . ($keep ? $line : ' *');
			}
		}

		return [self::withText($doc, $texts[0]), self::withText($doc, $texts[1])];
	}

	private static function withText(Doc $doc, string $text): Doc
	{
		return new Doc(
			$text,
			$doc->getStartLine(),
			$doc->getStartFilePos(),
			$doc->getStartTokenPos(),
			$doc->getEndLine(),
			$doc->getEndFilePos(),
			$doc->getEndTokenPos(),
		);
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

	/**
	 * @param Seed::Enter|Seed::EnterMaybe|Seed::Leave|Seed::LeaveMaybe|Seed::LeaveFlags|Seed::End $method
	 */
	private function call(string $method, int $line, int $anchor, ?Include_ $include): SeedStatement
	{
		return new SeedStatement($method, $this->attributes($line, $anchor, $include));
	}

	/**
	 * @return array<string, mixed>
	 */
	private function attributes(int $line, int $anchor, ?Include_ $include): array
	{
		return self::positions($line, $line, $anchor) + [
			self::SyntheticAttribute => true,
			self::IncludeAttribute => $include,
		];
	}

	/**
	 * @return array<string, int>
	 */
	private static function positions(int $startLine, int $endLine, int $anchor): array
	{
		// An empty token range before $anchor: php-parser's format-preserving printer, which PHPStan's fixer runs over
		// the analysed statements, prints the node as nothing; a node without a range makes the printer fail.
		return [
			'startLine' => $startLine,
			'endLine' => $endLine,
			'startTokenPos' => $anchor,
			'endTokenPos' => $anchor - 1,
		];
	}

}
