<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Typing;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor;
use PhpParser\NodeVisitorAbstract;
use PHPStan\Analyser\Scope;
use function array_keys;
use function array_map;
use function array_pop;
use function is_array;
use function is_int;
use function is_string;
use function preg_match_all;

/**
 * Which top-level writes of a declared output reach a point: the position of the last write on each path is the type
 * of Seed::writer('<name>'), set by markers after the writes (0: the value the file started with), so PHPStan's own
 * flow (exit, never, loops, try) decides what reaches. A write that only may happen (a by-reference argument) adds
 * its position to the ones before. An include statement is a write of what its targets write, by the leave marker.
 */
final class OutputWriters
{

	public const Attribute = 'orisai.spaghetti.writer';

	public const IncludeAttribute = 'orisai.spaghetti.writerInclude';

	public const Entry = 0;

	public static function expression(string $name): Expr
	{
		return new Expr\StaticCall(new FullyQualified(Seed::class), Seed::Writer, [new Arg(new String_($name))]);
	}

	/**
	 * @return list<int>|null
	 */
	public static function reaching(Scope $scope, string $name): ?array
	{
		$type = $scope->getType(self::expression($name));
		if (!$type->isConstantScalarValue()->yes() || !$type->isInteger()->yes()) {
			return null;
		}

		return array_map(static fn ($value): int => is_int($value) ? $value : -1, $type->getConstantScalarValues());
	}

	/**
	 * @return array<string, true>
	 */
	public static function declaredIn(string $header): array
	{
		preg_match_all('~@(?:phpstan-)?var-out\s[^\n]*?\$(\w+)~', $header, $matches);
		$names = [];
		foreach ($matches[1] as $name) {
			$names[$name] = true;
		}

		return $names;
	}

	/**
	 * @param array<Stmt> $stmts
	 * @param array<string, true> $names
	 * @return array<Stmt>
	 */
	public static function mark(array $stmts, array $names): array
	{
		$marked = [];
		foreach ($stmts as $stmt) {
			$marked[] = $stmt;
			if (
				$stmt instanceof SeedStatement
				|| $stmt instanceof Stmt\ClassLike
				|| $stmt instanceof Stmt\Function_
			) {
				continue;
			}

			$writes = [];
			if ($stmt instanceof Stmt\If_) {
				// Each branch runs after the conditions before it.
				$writes = self::writes($stmt->cond, $names);
				$stmt->stmts = self::start(self::mark($stmt->stmts, $names), $writes);
				foreach ($stmt->elseifs as $elseIf) {
					$writes = [...$writes, ...self::writes($elseIf->cond, $names)];
					$elseIf->stmts = self::start(self::mark($elseIf->stmts, $names), $writes);
				}

				if ($stmt->else !== null) {
					$stmt->else->stmts = self::start(self::mark($stmt->else->stmts, $names), $writes);
				}
			} elseif ($stmt instanceof Stmt\While_) {
				$atStart = self::writes($stmt->cond, $names);
				$writes = $atStart;
				$stmt->stmts = self::start(self::mark($stmt->stmts, $names), $atStart);
			} elseif ($stmt instanceof Stmt\Do_) {
				$writes = self::writes($stmt->cond, $names);
				$stmt->stmts = self::mark($stmt->stmts, $names);
			} elseif ($stmt instanceof Stmt\For_) {
				$atStart = self::writes([...$stmt->init, ...$stmt->cond], $names);
				$writes = [...$atStart, ...self::writes($stmt->loop, $names)];
				$stmt->stmts = self::start(self::mark($stmt->stmts, $names), $atStart);
			} elseif ($stmt instanceof Stmt\Foreach_) {
				$atStart = self::writes(
					[$stmt->expr, ...($stmt->keyVar !== null ? [self::target($stmt->keyVar)] : []), self::target(
						$stmt->valueVar,
					)],
					$names,
				);
				$writes = $atStart;
				$stmt->stmts = self::start(self::mark($stmt->stmts, $names), $atStart);
			} elseif ($stmt instanceof Stmt\Switch_) {
				foreach ($stmt->cases as $case) {
					$case->stmts = self::mark($case->stmts, $names);
				}

				// The subject is evaluated before any case; a case falls through into the next.
				array_pop($marked);
				$marked = [...$marked, ...self::start([$stmt], self::writes($stmt->cond, $names))];

				continue;
			} elseif ($stmt instanceof Stmt\TryCatch) {
				$stmt->stmts = self::mark($stmt->stmts, $names);
				foreach ($stmt->catches as $catch) {
					$caught = $catch->var !== null ? self::writes([self::target($catch->var)], $names) : [];
					$catch->stmts = self::start(self::mark($catch->stmts, $names), $caught);
				}

				if ($stmt->finally !== null) {
					$stmt->finally->stmts = self::mark($stmt->finally->stmts, $names);
				}
			} elseif ($stmt instanceof Stmt\Block || $stmt instanceof Stmt\Declare_) {
				$stmt->stmts = self::mark($stmt->stmts ?? [], $names);
			} else {
				$include = self::includeOf($stmt);
				if ($include !== null) {
					$include->setAttribute(self::IncludeAttribute, array_keys($names));
				}

				foreach (self::writes($stmt, $names) as $write) {
					$marked[] = self::marker($write, $stmt->getEndLine(), $stmt->getEndTokenPos() + 1);
				}

				continue;
			}

			// After a statement with nested statements, a write of its own may have been followed by others: added.
			foreach ($writes as [$name, $position]) {
				$marked[] = self::marker([$name, $position, false], $stmt->getEndLine(), $stmt->getEndTokenPos() + 1);
			}
		}

		return $marked;
	}

	/**
	 * An include statement, after which SeedVisitor puts the leave markers.
	 */
	private static function includeOf(Stmt $stmt): ?Expr\Include_
	{
		if (!$stmt instanceof Stmt\Expression) {
			return null;
		}

		$expr = $stmt->expr instanceof Expr\Assign ? $stmt->expr->expr : $stmt->expr;

		return $expr instanceof Expr\Include_ ? $expr : null;
	}

	/**
	 * @param array<string, true> $names
	 * @return list<SeedStatement>
	 */
	public static function entry(array $names, int $line, int $anchor): array
	{
		$markers = [];
		foreach ($names as $name => $_) {
			$markers[] = self::marker([$name, self::Entry, true], $line, $anchor);
		}

		return $markers;
	}

	/**
	 * @param array<Stmt> $stmts
	 * @param list<array{string, int, bool}> $writes
	 * @return array<Stmt>
	 */
	private static function start(array $stmts, array $writes): array
	{
		if ($stmts === [] || $writes === []) {
			return $stmts;
		}

		$first = $stmts[0];
		$comments = $first->getComments();
		$anchor = $comments !== [] ? $comments[0]->getStartTokenPos() : $first->getStartTokenPos();
		$markers = [];
		foreach ($writes as $write) {
			$markers[] = self::marker($write, $first->getStartLine(), $anchor);
		}

		return [...$markers, ...$stmts];
	}

	/**
	 * @param array{string, int, bool} $write
	 */
	private static function marker(array $write, int $line, int $anchor): SeedStatement
	{
		return new SeedStatement(Seed::Wrote, [
			'startLine' => $line,
			'endLine' => $line,
			'startTokenPos' => $anchor,
			'endTokenPos' => $anchor - 1,
			SeedVisitor::SyntheticAttribute => true,
			self::Attribute => $write,
		]);
	}

	// A loop variable or a caught exception is assigned like the target of an assignment.
	private static function target(Expr $var): Expr
	{
		return new Expr\Assign($var, new Expr\ConstFetch(new Node\Name('null')));
	}

	/**
	 * The writes of the names at the top level of a node, in the order PHP makes them: whether each overwrites what
	 * came before.
	 *
	 * @param Node|array<Node> $nodes
	 * @param array<string, true> $names
	 * @return list<array{string, int, bool}>
	 */
	private static function writes($nodes, array $names): array
	{
		$visitor = new class ($names) extends NodeVisitorAbstract {

			/** @var array<string, true> */
			private array $names;

			/** @var list<array{string, int, bool}> */
			public array $writes = [];

			/**
			 * @param array<string, true> $names
			 */
			public function __construct(array $names)
			{
				$this->names = $names;
			}

			public function enterNode(Node $node): ?int
			{
				return $node instanceof Expr\Closure
					|| $node instanceof Expr\ArrowFunction
					|| $node instanceof Stmt\ClassLike
					|| $node instanceof Stmt\Function_
					? NodeVisitor::DONT_TRAVERSE_CHILDREN
					: null;
			}

			public function leaveNode(Node $node): ?int
			{
				if (
					$node instanceof Expr\Assign
					|| $node instanceof Expr\AssignRef
					|| $node instanceof Expr\AssignOp
					|| $node instanceof Expr\PreInc
					|| $node instanceof Expr\PostInc
					|| $node instanceof Expr\PreDec
					|| $node instanceof Expr\PostDec
				) {
					OutputWriters::targets($node->var, $this->names, $this->writes);
				} elseif ($node instanceof Expr\CallLike && !$node->isFirstClassCallable()) {
					// Passed by reference or not: the write may happen, so the writes before still reach.
					foreach ($node->getArgs() as $arg) {
						$value = $arg->value;
						if (
							$value instanceof Expr\Variable
							&& is_string($value->name)
							&& isset($this->names[$value->name])
						) {
							$this->writes[] = [$value->name, $value->getStartFilePos(), false];
						}
					}
				}

				return null;
			}

		};
		(new NodeTraverser($visitor))->traverse(is_array($nodes) ? $nodes : [$nodes]);

		return $visitor->writes;
	}

	/**
	 * @param array<string, true> $names
	 * @param list<array{string, int, bool}> $writes
	 */
	public static function targets(Expr $var, array $names, array &$writes): void
	{
		if ($var instanceof Expr\List_ || $var instanceof Expr\Array_) {
			foreach ($var->items as $item) {
				if ($item !== null) {
					self::targets($item->value, $names, $writes);
				}
			}

			return;
		}

		while ($var instanceof Expr\ArrayDimFetch) {
			$var = $var->var;
		}

		if ($var instanceof Expr\Variable && is_string($var->name) && isset($names[$var->name])) {
			$writes[] = [$var->name, $var->getStartFilePos(), true];
		}
	}

}
