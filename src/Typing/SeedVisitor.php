<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Typing;

use OriPhpstan\Spaghetti\Seam\Effects\FileFlow;
use OriPhpstan\Spaghetti\Seam\Effects\Selection;
use OriPhpstan\Spaghetti\Summary\HeaderTags;
use PhpParser\Comment\Doc;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\Include_;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\CloningVisitor;
use PhpParser\NodeVisitorAbstract;
use PHPStan\Php\PhpVersion;
use function array_fill_keys;
use function array_pop;
use function array_reverse;
use function array_slice;
use function array_splice;
use function array_unshift;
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

	/** The writes by name before a Seed::Named marker. */
	public const WritesAttribute = 'orisai.spaghetti.writes';

	/** On the header of a file: it was the doc comment of a function or a class, which its other tags describe. */
	public const DeclarationAttribute = 'orisai.spaghetti.declaration';

	/** The include statement after a Seed::Throws marker. */
	public const StatementAttribute = 'orisai.spaghetti.statement';

	/** The flags a Seed::Reset marker sets. */
	public const FlagsAttribute = 'orisai.spaghetti.flags';

	private int $phpVersionId;

	/**
	 * @var list<array{list<array{Expr, CallLike|null, int}>, bool}> per open statement its writes by name so far, and
	 *     whether an include follows one
	 */
	private array $statements = [];

	/** @var array<int, bool> per open function-like whether it includes a file or uses variables by name */
	private array $functions = [];

	private HeaderTags $tags;

	public function __construct(PhpVersion $phpVersion, HeaderTags $tags)
	{
		$this->tags = $tags;
		$this->phpVersionId = $phpVersion->getVersionId();
	}

	/**
	 * @param array<Node> $nodes
	 * @return array<Node>|null
	 */
	public function beforeTraverse(array $nodes): ?array
	{
		$this->statements = [];
		$this->functions = [];
		$namespace = null;
		foreach ($nodes as $node) {
			if ($node instanceof Stmt\Namespace_) {
				$namespace = $node;

				break;
			}
		}

		if ($namespace !== null) {
			$namespace->stmts = $this->seedScript($this->withHeadersBefore($nodes, $namespace));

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

	public function enterNode(Node $node): ?Node
	{
		if (self::isListed($node)) {
			$this->statements[] = [[], false];
		}

		if ($node instanceof Node\FunctionLike) {
			$this->functions[] = false;
		}

		$function = count($this->functions) - 1;
		if ($function >= 0 && ($node instanceof Include_ || ByNameWrites::isByName($node))) {
			$this->functions[$function] = true;
		}

		$statement = count($this->statements) - 1;
		if ($node instanceof Include_ && $statement >= 0 && $this->statements[$statement][0] !== []) {
			$this->statements[$statement][1] = true;
		}

		return null;
	}

	/**
	 * @return array<Node>|null
	 */
	public function leaveNode(Node $node): ?array
	{
		$statement = count($this->statements) - 1;
		if (
			$statement >= 0
			&& (
				$node instanceof Expr
				|| $node instanceof Stmt\Global_
			)
			&& !$node instanceof Expr\Variable
		) {
			foreach (ByNameWrites::of($node, $this->phpVersionId) as $write) {
				$this->statements[$statement][0][] = $write;
			}
		}

		if ($node instanceof Node\FunctionLike) {
			$marked = array_pop($this->functions) ?? false;
			if ($node instanceof Expr\ArrowFunction) {
				$outer = count($this->functions) - 1;
				if ($marked && $outer >= 0) {
					$this->functions[$outer] = true;
				}
			} elseif ($marked) {
				$this->resetFlags($node);
			}
		}

		if (!$node instanceof Stmt || !self::isListed($node)) {
			return null;
		}

		[$writes, $between] = array_pop($this->statements) ?? [[], false];
		$after = $node instanceof Stmt\Expression ? $this->leaveInclude($node) : [];
		$included = $after !== [] ? $after[0]->getAttribute(self::IncludeAttribute) : null;
		$settled = [];
		foreach ($writes as [$write, $call, $argument]) {
			if ($write !== $included) {
				$settled[] = [
					$write,
					$call,
					$argument,
					!$node instanceof Stmt\Expression || !ByNameWrites::dependsOnAssigned($write, $node),
				];
			}
		}

		$before = $between ? [$this->named($settled, $node->getStartLine(), self::anchorBefore($node))] : [];
		$throwing = self::throwingInclude($node);
		if ($throwing !== null) {
			$before[] = new SeedStatement(
				Seed::Throws,
				$this->attributes($node->getStartLine(), self::anchorBefore($node), $throwing)
					+ [self::StatementAttribute => $node],
			);
		}

		if ($settled !== []) {
			$this->nameInBlocks($node, $settled);
			$after[] = $this->named($settled, $node->getEndLine(), $node->getEndTokenPos() + 1);
		}

		if ($node instanceof Stmt\Foreach_) {
			$targets = $node->byRef ? [$node->valueVar, $node->expr] : [$node->valueVar];
			if ($node->keyVar !== null) {
				$targets[] = $node->keyVar;
			}

			$written = [];
			foreach (ByNameWrites::ofTargets($targets) as [$write, $call, $argument]) {
				$written[] = [$write, $call, $argument, true];
			}

			if ($written !== [] && $node->stmts !== []) {
				$this->nameInBlocks($node, $written);
			} elseif ($written !== []) {
				$after[] = $this->named($written, $node->getEndLine(), $node->getEndTokenPos() + 1);
			}
		}

		$unset = $node instanceof Stmt\Unset_ ? self::unsetArguments($node) : [];
		if ($unset !== []) {
			$after[] = $this->reset($unset, $node->getEndLine(), $node->getEndTokenPos() + 1);
		}

		if ($before === [] && ($after === [] || $node instanceof Stmt\Return_)) {
			return null;
		}

		return [...$before, $node, ...($node instanceof Stmt\Return_ ? [] : $after)];
	}

	/**
	 * Whether the node is a statement of a statement list, not a part of one (`else`, `case`, `catch`).
	 */
	private static function isListed(Node $node): bool
	{
		return $node instanceof Stmt
			&& !$node instanceof Stmt\ElseIf_
			&& !$node instanceof Stmt\Else_
			&& !$node instanceof Stmt\Case_
			&& !$node instanceof Stmt\Catch_
			&& !$node instanceof Stmt\Finally_;
	}

	/**
	 * Before the statements of each block the conditions of a statement lead to.
	 *
	 * @param list<array{Expr, CallLike|null, int, bool}> $writes
	 */
	private function nameInBlocks(Stmt $stmt, array $writes): void
	{
		$blocks = [];
		if ($stmt instanceof Stmt\If_) {
			$blocks = [$stmt, ...$stmt->elseifs];
			if ($stmt->else !== null) {
				$blocks[] = $stmt->else;
			}
		} elseif ($stmt instanceof Stmt\Switch_) {
			$blocks = $stmt->cases;
		} elseif (
			$stmt instanceof Stmt\While_
			|| $stmt instanceof Stmt\Do_
			|| $stmt instanceof Stmt\For_
			|| $stmt instanceof Stmt\Foreach_
		) {
			$blocks = [$stmt];
		}

		foreach ($blocks as $block) {
			$first = $block->stmts[0] ?? null;
			if ($first !== null) {
				array_unshift(
					$block->stmts,
					$this->named($writes, $first->getStartLine(), self::anchorBefore($first)),
				);
			}
		}
	}

	private function resetFlags(Node\FunctionLike $function): void
	{
		if (
			!$function instanceof Stmt\Function_
			&& !$function instanceof Stmt\ClassMethod
			&& !$function instanceof Expr\Closure
		) {
			return; // @codeCoverageIgnore an arrow function and a property hook have no statement list of their own
		}

		$first = $function->stmts[0] ?? null;
		if ($first === null || $function->stmts === null) {
			return; // @codeCoverageIgnore what marks the function is in its body
		}

		array_unshift(
			$function->stmts,
			$this->reset(
				[OnceFlags::Unresolved, ...OnceFlags::argumentFlags()],
				$first->getStartLine(),
				self::anchorBefore($first),
			),
		);
	}

	/**
	 * @return list<string> the flags of the variables of the script the statement removes
	 */
	private static function unsetArguments(Stmt\Unset_ $stmt): array
	{
		$flags = [];
		foreach ($stmt->vars as $variable) {
			if (
				$variable instanceof Variable
				&& is_string($variable->name)
				&& in_array($variable->name, OnceFlags::Arguments, true)
			) {
				$flags[] = OnceFlags::argument($variable->name);
			}
		}

		return $flags;
	}

	/**
	 * @param list<array{Expr, CallLike|null, int, bool}> $writes
	 */
	private function named(array $writes, int $line, int $anchor): SeedStatement
	{
		return new SeedStatement(
			Seed::Named,
			$this->attributes($line, $anchor, null) + [self::WritesAttribute => $writes],
		);
	}

	/**
	 * @param list<string> $flags
	 */
	private function reset(array $flags, int $line, int $anchor): SeedStatement
	{
		return new SeedStatement(
			Seed::Reset,
			$this->attributes($line, $anchor, null) + [self::FlagsAttribute => array_fill_keys($flags, false)],
		);
	}

	/** The token a marker before the statement stands at: its first comment's, else its own. */
	private static function anchorBefore(Stmt $stmt): int
	{
		$comments = $stmt->getComments();

		return $comments !== [] ? $comments[0]->getStartTokenPos() : $stmt->getStartTokenPos();
	}

	/**
	 * The include of a statement that does nothing else that may throw.
	 */
	private static function throwingInclude(Stmt $stmt): ?Include_
	{
		$include = $stmt instanceof Stmt\Expression || $stmt instanceof Stmt\Return_ ? $stmt->expr : null;
		if ($include instanceof Assign && $include->var instanceof Variable) {
			$include = $include->expr;
		}

		if (!$include instanceof Include_) {
			return null;
		}

		$call = (new NodeFinder())->findFirst(
			[$include->expr],
			static fn (Node $node): bool => $node instanceof Include_
				|| $node instanceof Expr\Throw_
				|| ($node instanceof CallLike && !(
					$node instanceof Expr\FuncCall
					&& $node->name instanceof Node\Name
					&& $node->name->toLowerString() === 'dirname'
				)),
		);

		return $call === null ? $include : null;
	}

	/**
	 * The markers after an include statement.
	 *
	 * @return list<SeedStatement>
	 */
	private function leaveInclude(Stmt\Expression $node): array
	{
		$include = $node->expr;
		if ($include instanceof Assign && $include->expr instanceof Include_) {
			if ($include->var instanceof Variable && is_string($include->var->name)) {
				$include->expr->setAttribute(self::AssignedAttribute, $include->var->name);
			}

			$include = $include->expr;
		}

		if (!$include instanceof Include_) {
			return [];
		}

		$line = $node->getEndLine();
		$anchor = $node->getEndTokenPos() + 1;

		return [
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
				$header = self::header($stmts, $this->tags);
				$outputs = $header !== null ? self::declaredOutputs($header[0]) : [];

				$optionals = $header !== null ? OptionalDefaults::declaredIn($header[0]) : [];
				if ($optionals !== []) {
					$stmts = OptionalDefaults::mark($stmts, $optionals);
				}

				$line = $stmts[$first]->getStartLine();
				$last = $stmts[count($stmts) - 1];
				$stmts[] = $this->call(Seed::End, $last->getEndLine(), $last->getEndTokenPos() + 1, null);
				$anchor = self::anchorBefore($stmts[$first]);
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
					new FileFlow(array_values(array_slice($stmts, 0, -1)), $outputs, $this->phpVersionId),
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

	/**
	 * The namespace's statements, after the headers that stand up to its `namespace` keyword, which PHPStan does not
	 * apply in it.
	 *
	 * @param array<Node> $nodes
	 * @return array<Stmt>
	 */
	private function withHeadersBefore(array $nodes, Stmt\Namespace_ $namespace): array
	{
		if ($namespace->stmts === []) {
			return [];
		}

		$anchor = self::anchorBefore($namespace->stmts[0]);
		$headers = [];
		foreach ($nodes as $node) {
			$kept = [];
			$moved = [];
			foreach ($node->getComments() as $comment) {
				if ($comment instanceof Doc && $this->tags->declares($comment->getText(), [])) {
					$moved[] = $comment;
				} else {
					$kept[] = $comment;
				}
			}

			if ($moved !== []) {
				$node->setAttribute('comments', $kept);
				$headers[] = self::headerStatement($moved, $anchor);
			}

			if ($node === $namespace) {
				break;
			}
		}

		return [...$headers, ...$namespace->stmts];
	}

	private function takeHeader(Stmt $first): ?Stmt\Nop
	{
		// The header is applied before the sites' types, which may narrow it, so its doc comments move off the first
		// statement; a doc a statement's @var may describe by itself stays, an assignment's when it names what is assigned.
		if ($first instanceof Stmt\Foreach_ || $first instanceof Stmt\Static_ || $first instanceof Stmt\Global_) {
			return null;
		}

		if ($first->getDocComment() === null) {
			return null;
		}

		$written = self::writtenNames($first);
		$declaration = $first->getDocComment();
		$kept = [];
		$moved = [];
		foreach ($first->getComments() as $comment) {
			if (!$comment instanceof Doc || !$this->tags->declares($comment->getText(), $written)) {
				$kept[] = $comment;

				continue;
			}

			preg_match_all(
				'~@(?:(?:phan-|phpstan-|psalm-)?var|orisai-spaghetti-var-(?:out|optional))\s([^\n]*)~',
				$comment->getText(),
				$tags,
			);
			if ($written !== [] && $this->describesWritten($tags[1], $written)) {
				[$own, $header] = $this->split($comment, $written);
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

		$header = self::headerStatement($moved, $moved[count($moved) - 1]->getEndTokenPos() + 1);
		$header->setAttribute(
			self::DeclarationAttribute,
			self::isDescribed($first) && !in_array($declaration, $kept, true),
		);

		return $header;
	}

	private static function isDescribed(Node $node): bool
	{
		return $node instanceof Stmt\Function_ || $node instanceof Stmt\ClassLike;
	}

	/**
	 * An empty statement with the doc comments: PHPStan applies their @var tags as a file-level PHPDoc.
	 *
	 * @param non-empty-list<Doc> $docs
	 */
	private static function headerStatement(array $docs, int $anchor): Stmt\Nop
	{
		$attributes = self::positions($docs[0]->getStartLine(), $docs[count($docs) - 1]->getEndLine(), $anchor);

		return new Stmt\Nop(['comments' => $docs, self::HeaderAttribute => true] + $attributes);
	}

	/**
	 * The first doc comment before the end of the first statement that declares a variable (HeaderTags::declares()), of
	 * a statement's the last.
	 *
	 * @param array<Node> $nodes
	 * @param bool $outside whether as in a file outside the analysed paths, where a clobbered variable makes a header
	 * @return array{string, int, array<string, true>, bool}|null as headerDocs()
	 */
	public static function header(array $nodes, HeaderTags $tags, bool $outside = false): ?array
	{
		$docs = self::headerDocs($nodes, $tags, $outside);
		if ($docs === []) {
			return null;
		}

		[$doc, $written, $declaration] = $docs[0];

		return [$doc->getText(), $doc->getStartLine(), $written, $declaration];
	}

	/**
	 * The header and, after it, the doc comments one of which is the header where those before it are gone.
	 *
	 * @param array<Node> $nodes
	 * @return list<array{Doc, array<string, true>, bool}> each with the variables its statement writes and whether the
	 *     statement declares a function or a class, which the other tags describe
	 */
	public static function headerDocs(array $nodes, HeaderTags $tags, bool $outside = false): array
	{
		$docs = [];
		foreach ($nodes as $node) {
			if ($node instanceof Stmt\Namespace_) {
				return [...$docs, ...self::headerDocs($node->stmts, $tags, $outside)];
			}

			if ($node->getAttribute(self::SyntheticAttribute) === true) {
				continue;
			}

			$written = $node instanceof Stmt && $node->getDocComment() !== null ? self::writtenNames($node) : [];
			foreach (array_reverse($node->getComments()) as $comment) {
				if (
					$comment instanceof Doc
					&& (
						$tags->declares($comment->getText(), $written)
						|| ($outside && $tags->clobbered($comment->getText()) !== [])
					)
				) {
					$docs[] = [
						$comment,
						$written,
						self::isOfDeclaration($comment, $node),
					];
				}
			}

			if (!self::isBeforeFirst($node)) {
				break;
			}
		}

		return $docs;
	}

	/**
	 * Whether a doc comment up to the first statement, but for the one of a function or a class, marks the file `@internal`.
	 *
	 * @param array<Node> $nodes
	 */
	public static function isInternal(array $nodes, HeaderTags $tags): bool
	{
		foreach ($nodes as $node) {
			if ($node->getAttribute(self::SyntheticAttribute) === true) {
				continue;
			}

			foreach ($node->getComments() as $comment) {
				if (
					$comment instanceof Doc
					&& $tags->isInternal($comment->getText())
					&& !self::isOfDeclaration($comment, $node)
				) {
					return true;
				}
			}

			if ($node instanceof Stmt\Namespace_) {
				return self::isInternal($node->stmts, $tags);
			}

			if (!self::isBeforeFirst($node)) {
				break;
			}
		}

		return false;
	}

	private static function isOfDeclaration(Doc $comment, Node $node): bool
	{
		return $comment === $node->getDocComment()
			&& (self::isDescribed($node) || $node->getAttribute(self::DeclarationAttribute) === true);
	}

	private static function isBeforeFirst(Node $node): bool
	{
		return $node instanceof Stmt\Declare_
			|| $node instanceof Stmt\InlineHTML
			|| $node instanceof Stmt\Use_
			|| $node instanceof Stmt\GroupUse
			|| $node instanceof Stmt\Nop;
	}

	/**
	 * What the statement itself writes, which a doc comment on it describes.
	 *
	 * @return array<string, true>
	 */
	private static function writtenNames(Stmt $stmt): array
	{
		return Selection::writtenAsHeaderPlacement($stmt);
	}

	/**
	 * @param array<string> $tags
	 * @param array<string, true> $written
	 */
	private function describesWritten(array $tags, array $written): bool
	{
		foreach ($tags as $tag) {
			if (preg_match('~\$(\w+)~', $tag, $match) !== 1 || isset($written[$match[1]])) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Splits a doc into the `@var` tags describing what the statement assigns and the rest, the header; each keeps the
	 * doc's lines in place. A doc whose tags cannot be told apart by line stays whole with the statement.
	 *
	 * @param array<string, true> $written
	 * @return array{Doc|null, Doc|null} the assignment's doc and the header's
	 */
	private function split(Doc $doc, array $written): array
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
				$blocks[] = preg_match('~^(?:phan-|phpstan-|psalm-)?var$~', $match[1]) === 1
					&& $this->describesWritten([$match[2]], $written);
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
