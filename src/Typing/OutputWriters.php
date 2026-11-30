<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Typing;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PHPStan\Analyser\Scope;
use function array_keys;
use function array_map;
use function array_pop;
use function get_object_vars;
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

	public const ThrowAttribute = 'orisai.spaghetti.writerThrow';

	public const Entry = 0;

	public static function expression(string $name): Expr
	{
		return new Expr\StaticCall(new FullyQualified(Seed::class), Seed::Writer, [new Arg(new String_($name))]);
	}

	/**
	 * @return list<int>|null
	 */
	public static function reaching(Scope $scope, string $name, ?Node $at = null): ?array
	{
		$type = $scope->getType(self::expression($name));
		if (!$type->isConstantScalarValue()->yes() || !$type->isInteger()->yes()) {
			return null;
		}

		$reaching = array_map(
			static fn ($value): int => is_int($value) ? $value : -1,
			$type->getConstantScalarValues(),
		);
		$before = $at !== null ? $at->getAttribute(self::ThrowAttribute) : null;
		/** @var list<array{string, int, bool}> $writes */
		$writes = is_array($before) ? $before : [];
		foreach ($writes as [$written, $position, $overwrites]) {
			if ($written === $name) {
				$reaching = $overwrites ? [$position] : [...$reaching, $position];
			}
		}

		return $reaching;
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
				self::beforeThrows(
					[$stmt->cond, ...array_map(
						static fn (Stmt\ElseIf_ $elseIf): Expr => $elseIf->cond,
						$stmt->elseifs,
					)],
					$names,
				);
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
				self::beforeThrows([$stmt->cond], $names);
				$atStart = self::writes($stmt->cond, $names);
				$writes = $atStart;
				$stmt->stmts = self::start(self::mark($stmt->stmts, $names), $atStart);
			} elseif ($stmt instanceof Stmt\Do_) {
				self::beforeThrows([$stmt->cond], $names);
				$writes = self::writes($stmt->cond, $names);
				$stmt->stmts = self::mark($stmt->stmts, $names);
			} elseif ($stmt instanceof Stmt\For_) {
				self::beforeThrows($stmt->init, $names);
				self::beforeThrows($stmt->cond, $names);
				self::beforeThrows($stmt->loop, $names);
				$atStart = self::writes([...$stmt->init, ...$stmt->cond], $names);
				$writes = [...$atStart, ...self::writes($stmt->loop, $names)];
				$stmt->stmts = self::start(self::mark($stmt->stmts, $names), $atStart);
			} elseif ($stmt instanceof Stmt\Foreach_) {
				self::beforeThrows([$stmt->expr], $names);
				$atStart = self::writes(
					[$stmt->expr, ...($stmt->keyVar !== null ? [self::target($stmt->keyVar)] : []), self::target(
						$stmt->valueVar,
					)],
					$names,
				);
				$writes = $atStart;
				$stmt->stmts = self::start(self::mark($stmt->stmts, $names), $atStart);
			} elseif ($stmt instanceof Stmt\Switch_) {
				self::beforeThrows([$stmt->cond], $names);
				$conds = [];
				foreach ($stmt->cases as $case) {
					if ($case->cond !== null) {
						$conds[] = $case->cond;
						self::beforeThrows($conds, $names);
					}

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
				self::beforeThrows([$stmt], $names);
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
	 * The markers stand between statements: a throw expression is told the writes of its statement made before it.
	 *
	 * @param array<Node> $parts
	 * @param array<string, true> $names
	 */
	private static function beforeThrows(array $parts, array $names): void
	{
		foreach ((new NodeFinder())->findInstanceOf($parts, Expr\Throw_::class) as $throw) {
			$throw->setAttribute(self::ThrowAttribute, self::writes($parts, $names, $throw));
		}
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
	 * The writes of the names at the top level of the nodes, in the order PHP makes them, up to the node $until when
	 * given: whether each overwrites what came before (made on every path to the end of the nodes, or to $until).
	 *
	 * @param Node|array<Node> $nodes
	 * @param array<string, true> $names
	 * @return list<array{string, int, bool}>
	 */
	private static function writes($nodes, array $names, ?Node $until = null): array
	{
		$writes = [];
		self::walk(is_array($nodes) ? $nodes : [$nodes], true, $names, $until, $writes);

		return $writes;
	}

	/**
	 * @param array<mixed> $nodes
	 * @param array<string, true> $names
	 * @param list<array{string, int, bool}> $writes
	 */
	private static function walk(array $nodes, bool $certain, array $names, ?Node $until, array &$writes): bool
	{
		foreach ($nodes as $node) {
			if ($node instanceof Node && self::visit($node, $certain, $names, $until, $writes)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether $until is reached in the node.
	 *
	 * @param array<string, true> $names
	 * @param list<array{string, int, bool}> $writes
	 */
	private static function visit(Node $node, bool $certain, array $names, ?Node $until, array &$writes): bool
	{
		if ($node === $until) {
			return true;
		}

		if (
			$node instanceof Expr\Closure
			|| $node instanceof Expr\ArrowFunction
			|| $node instanceof Stmt\ClassLike
			|| $node instanceof Stmt\Function_
		) {
			return false;
		}

		if (
			$node instanceof Expr\BinaryOp\BooleanAnd
			|| $node instanceof Expr\BinaryOp\BooleanOr
			|| $node instanceof Expr\BinaryOp\LogicalAnd
			|| $node instanceof Expr\BinaryOp\LogicalOr
			|| $node instanceof Expr\BinaryOp\Coalesce
		) {
			return self::visit($node->left, $certain, $names, $until, $writes)
				|| self::visit(
					$node->right,
					$certain && self::contains($node->right, $until),
					$names,
					$until,
					$writes,
				);
		}

		if ($node instanceof Expr\Ternary) {
			if (self::visit($node->cond, $certain, $names, $until, $writes)) {
				return true;
			}

			$branches = $node->if !== null ? [$node->if, $node->else] : [$node->else];
			foreach ($branches as $branch) {
				if (self::contains($branch, $until)) {
					return self::visit($branch, $certain, $names, $until, $writes);
				}
			}

			// Only one branch runs, and that one is reached.
			return self::walk($branches, false, $names, $until, $writes);
		}

		if ($node instanceof Expr\Match_) {
			return self::visitMatch($node, $certain, $names, $until, $writes);
		}

		if (
			$node instanceof Expr\Assign
			|| $node instanceof Expr\AssignRef
			|| $node instanceof Expr\AssignOp
		) {
			if (
				self::visit($node->expr, $certain, $names, $until, $writes)
				|| self::visit($node->var, $certain, $names, $until, $writes)
			) {
				return true;
			}

			self::targets($node->var, $names, $writes, $certain);

			return false;
		}

		if (
			$node instanceof Expr\PreInc
			|| $node instanceof Expr\PostInc
			|| $node instanceof Expr\PreDec
			|| $node instanceof Expr\PostDec
		) {
			if (self::visit($node->var, $certain, $names, $until, $writes)) {
				return true;
			}

			self::targets($node->var, $names, $writes, $certain);

			return false;
		}

		$properties = get_object_vars($node);
		foreach ($node->getSubNodeNames() as $subName) {
			$sub = $properties[$subName] ?? null;
			if (
				($sub instanceof Node && self::visit($sub, $certain, $names, $until, $writes))
				|| (is_array($sub) && self::walk($sub, $certain, $names, $until, $writes))
			) {
				return true;
			}
		}

		if ($node instanceof Expr\CallLike && !$node->isFirstClassCallable()) {
			// Passed by reference or not: the write may happen, so the writes before still reach.
			foreach ($node->getArgs() as $arg) {
				$value = $arg->value;
				if ($value instanceof Expr\Variable && is_string($value->name) && isset($names[$value->name])) {
					$writes[] = [$value->name, $value->getStartFilePos(), false];
				}
			}
		}

		return false;
	}

	/**
	 * The conditions of the arms run in their order, the default arm's after all of them; one arm's body runs.
	 *
	 * @param array<string, true> $names
	 * @param list<array{string, int, bool}> $writes
	 */
	private static function visitMatch(
		Expr\Match_ $match,
		bool $certain,
		array $names,
		?Node $until,
		array &$writes
	): bool
	{
		if (self::visit($match->cond, $certain, $names, $until, $writes)) {
			return true;
		}

		$within = null;
		foreach ($match->arms as $arm) {
			if (self::contains($arm, $until)) {
				$within = $arm;
			}
		}

		if ($within === null) {
			foreach ($match->arms as $arm) {
				self::walk([...$arm->conds ?? [], $arm->body], false, $names, $until, $writes);
			}

			return false;
		}

		foreach ($match->arms as $arm) {
			if ($arm === $within && $arm->conds !== null) {
				break;
			}

			if ($arm->conds !== null) {
				self::walk($arm->conds, $certain, $names, $until, $writes);
			}
		}

		$inBody = self::contains($within->body, $until);
		foreach ($within->conds ?? [] as $i => $cond) {
			if (self::contains($cond, $until)) {
				return self::visit($cond, $certain, $names, $until, $writes);
			}

			// Once a condition matches, the next ones do not run.
			self::visit($cond, $certain && (!$inBody || $i === 0), $names, $until, $writes);
		}

		return self::visit($within->body, $certain, $names, $until, $writes);
	}

	private static function contains(Node $node, ?Node $until): bool
	{
		return $until !== null
			&& $node->getStartFilePos() >= 0
			&& $node->getStartFilePos() <= $until->getStartFilePos()
			&& $until->getEndFilePos() <= $node->getEndFilePos();
	}

	/**
	 * @param array<string, true> $names
	 * @param list<array{string, int, bool}> $writes
	 */
	public static function targets(Expr $var, array $names, array &$writes, bool $overwrites = true): void
	{
		if ($var instanceof Expr\List_ || $var instanceof Expr\Array_) {
			foreach ($var->items as $item) {
				if ($item !== null) {
					self::targets($item->value, $names, $writes, $overwrites);
				}
			}

			return;
		}

		while ($var instanceof Expr\ArrayDimFetch) {
			$var = $var->var;
		}

		if ($var instanceof Expr\Variable && is_string($var->name) && isset($names[$var->name])) {
			$writes[] = [$var->name, $var->getStartFilePos(), $overwrites];
		}
	}

}
