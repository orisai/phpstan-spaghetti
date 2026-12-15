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
use function count;
use function in_array;
use function is_string;
use function preg_match_all;
use function strtolower;

/**
 * After each top-level statement that names an optional input, a marker giving the input the statement left certainly
 * defined for the first time, which PHPStan reads as mixed, its declared type joined with the defaults it assigned.
 *
 * @phpstan-type Defaults array<string, array{list<Expr>, bool, bool}>
 */
final class OptionalDefaults
{

	public const Attribute = 'orisai.spaghetti.defaulted';

	public static function expression(string $name): Expr
	{
		return new Expr\StaticCall(new FullyQualified(Seed::class), Seed::Optional, [new Arg(new String_($name))]);
	}

	/**
	 * Tracked with the declared type of an optional input while the input keeps the value it entered the file with:
	 * a write of the variable drops it.
	 */
	public static function entered(string $name): Expr
	{
		return new Expr\StaticCall(
			new FullyQualified(Seed::class),
			Seed::Entered,
			[new Arg(new Expr\Variable($name))],
		);
	}

	/**
	 * @return array<string, true>
	 */
	public static function declaredIn(string $header): array
	{
		preg_match_all('~@orisai-spaghetti-var-optional\s[^\n]*?\$(\w+)~', $header, $matches);
		$names = [];
		foreach ($matches[1] as $name) {
			$names[$name] = true;
		}

		return $names;
	}

	/**
	 * The variable an expression gives a default when it is not set, the default, and whether it keeps a set variable
	 * only when it is truthy: `$x ?? D`, `$x ?: D`, `isset($x) ? $x : D`, `!isset($x) ? D : $x`, `empty($x) ? D : $x`.
	 *
	 * @return array{string, Expr, bool}|null
	 */
	public static function defaultIn(Expr $expr): ?array
	{
		$nameOf = static fn (?Node $node): ?string => $node instanceof Expr\Variable && is_string($node->name)
			? $node->name
			: null;
		if ($expr instanceof Expr\BinaryOp\Coalesce) {
			$name = $nameOf($expr->left);

			return $name !== null ? [$name, $expr->right, false] : null;
		}

		if (!$expr instanceof Expr\Ternary) {
			return null;
		}

		$cond = $expr->cond;
		if ($expr->if === null) {
			$name = $nameOf($cond);

			return $name !== null ? [$name, $expr->else, true] : null;
		}

		$name = $nameOf($expr->if);
		if (
			$name !== null
			&& $cond instanceof Expr\Isset_
			&& count($cond->vars) === 1
			&& $nameOf($cond->vars[0]) === $name
		) {
			return [$name, $expr->else, false];
		}

		$name = $nameOf($expr->else);
		if ($name === null) {
			return null;
		}

		if (
			$cond instanceof Expr\BooleanNot
			&& $cond->expr instanceof Expr\Isset_
			&& count($cond->expr->vars) === 1
			&& $nameOf($cond->expr->vars[0]) === $name
		) {
			return [$name, $expr->if, false];
		}

		return $cond instanceof Expr\Empty_ && $nameOf($cond->expr) === $name ? [$name, $expr->if, true] : null;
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

			$defaults = self::defaultsOf($stmt, $names);
			if ($defaults === []) {
				continue;
			}

			$anchor = $stmt->getEndTokenPos() + 1;
			$marked[] = new SeedStatement(Seed::Defaulted, [
				'startLine' => $stmt->getEndLine(),
				'endLine' => $stmt->getEndLine(),
				'startTokenPos' => $anchor,
				'endTokenPos' => $anchor - 1,
				SeedVisitor::SyntheticAttribute => true,
				self::Attribute => $defaults,
			]);
		}

		return $marked;
	}

	/**
	 * The optional inputs a statement names, not those it writes in another way (by reference, an operator, a
	 * destructuring, a loop) or that an include or a function writing by name may change.
	 *
	 * @param array<string, true> $names
	 * @return Defaults each with the values it may assign and whether it tests for a falsy value
	 */
	private static function defaultsOf(Stmt $stmt, array $names): array
	{
		$visitor = new class ($names) extends NodeVisitorAbstract {

			/** @var array<string, true> */
			private array $names;

			/** @var array<string, array{list<Expr>, bool}> */
			public array $defaults = [];

			/** @var array<string, true> */
			public array $unknown = [];

			public bool $byName = false;

			/**
			 * @param array<string, true> $names
			 */
			public function __construct(array $names)
			{
				$this->names = $names;
			}

			public function enterNode(Node $node): ?int
			{
				if (
					$node instanceof Expr\Closure
					|| $node instanceof Expr\ArrowFunction
					|| $node instanceof Stmt\ClassLike
					|| $node instanceof Stmt\Function_
				) {
					return NodeVisitor::DONT_TRAVERSE_CHILDREN;
				}

				if (
					$node instanceof Expr\Include_
					|| ($node instanceof Expr\Variable && !is_string($node->name))
					|| (
						$node instanceof Expr\FuncCall
						&& $node->name instanceof Node\Name
						&& in_array(strtolower($node->name->toString()), ['extract', 'parse_str', 'mb_parse_str'], true)
					)
				) {
					$this->byName = true;
				}

				$name = $this->name($node);
				if ($name !== null) {
					$this->defaults[$name] ??= [[], false];
				}

				if (
					$node instanceof Expr\Assign
					&& (
						$node->var instanceof Expr\List_
						|| $node->var instanceof Expr\Array_
					)
				) {
					foreach ($node->var->items as $item) {
						if ($item !== null) {
							$this->unknownTarget($item->value);
						}
					}
				} elseif ($node instanceof Expr\Assign) {
					$assigned = $this->name($node->var);
					if ($assigned !== null) {
						$this->defaults[$assigned] ??= [[], false];
						$this->defaults[$assigned][0][] = $this->defaultOf($node->expr, $assigned);
					}
				} elseif ($node instanceof Expr\AssignOp\Coalesce) {
					$assigned = $this->name($node->var);
					if ($assigned !== null) {
						$this->defaults[$assigned] ??= [[], false];
						$this->defaults[$assigned][0][] = $node->expr;
					}
				} elseif (
					$node instanceof Expr\AssignOp
					|| $node instanceof Expr\AssignRef
					|| $node instanceof Expr\PreInc
					|| $node instanceof Expr\PostInc
					|| $node instanceof Expr\PreDec
					|| $node instanceof Expr\PostDec
				) {
					$this->unknownTarget($node->var);
				} elseif ($node instanceof Stmt\Foreach_) {
					$this->unknownTarget($node->valueVar);
					if ($node->keyVar !== null) {
						$this->unknownTarget($node->keyVar);
					}
				} elseif ($node instanceof Stmt\Catch_ && $node->var !== null) {
					$this->unknownTarget($node->var);
				} elseif (
					$node instanceof Stmt\Global_
					|| $node instanceof Stmt\Static_
					|| $node instanceof Stmt\Unset_
				) {
					foreach ($node->vars as $var) {
						$this->unknownTarget($var instanceof Stmt\StaticVar ? $var->var : $var);
					}
				} elseif ($node instanceof Expr\Empty_ || $node instanceof Expr\BooleanNot) {
					$tested = $this->name($node->expr);
					if ($tested !== null) {
						$this->defaults[$tested] = [$this->defaults[$tested][0] ?? [], true];
					}
				} elseif ($node instanceof Expr\Ternary && $node->if === null) {
					$tested = $this->name($node->cond);
					if ($tested !== null) {
						$this->defaults[$tested] = [$this->defaults[$tested][0] ?? [], true];
					}
				}

				return null;
			}

			private function defaultOf(Expr $expr, string $name): Expr
			{
				if ($expr instanceof Expr\BinaryOp\Coalesce && $this->name($expr->left) === $name) {
					return $expr->right;
				}

				if ($expr instanceof Expr\Ternary) {
					$if = $expr->if ?? $expr->cond;
					if ($this->name($if) === $name) {
						return $expr->else;
					}

					if ($this->name($expr->else) === $name && $expr->if !== null) {
						return $expr->if;
					}
				}

				return $expr;
			}

			private function unknownTarget(Expr $var): void
			{
				while ($var instanceof Expr\ArrayDimFetch || $var instanceof Expr\PropertyFetch) {
					$var = $var->var;
				}

				$name = $this->name($var);
				if ($name !== null) {
					$this->unknown[$name] = true;
				}
			}

			private function name(?Node $node): ?string
			{
				return $node instanceof Expr\Variable && is_string($node->name) && isset($this->names[$node->name])
					? $node->name
					: null;
			}

		};
		(new NodeTraverser($visitor))->traverse([$stmt]);
		if ($visitor->byName) {
			return [];
		}

		$guarded = self::guardedAssignment($stmt, $names);
		$defaults = [];
		foreach ($visitor->defaults as $name => [$values, $falsy]) {
			if (!isset($visitor->unknown[$name])) {
				$defaults[$name] = [$values, $falsy, $name === $guarded];
			}
		}

		return $defaults;
	}

	/**
	 * The optional input a guarded assignment defaults (`isset($x) || $x = D;`, `isset($x) or $x = D;`,
	 * `!isset($x) && $x = D;`), which PHPStan's scope leaves possibly defined after the statement.
	 *
	 * @param array<string, true> $names
	 */
	private static function guardedAssignment(Stmt $stmt, array $names): ?string
	{
		if (!$stmt instanceof Stmt\Expression) {
			return null;
		}

		$expr = $stmt->expr;
		if ($expr instanceof Expr\BinaryOp\BooleanOr || $expr instanceof Expr\BinaryOp\LogicalOr) {
			$test = $expr->left;
		} elseif (
			($expr instanceof Expr\BinaryOp\BooleanAnd || $expr instanceof Expr\BinaryOp\LogicalAnd)
			&& $expr->left instanceof Expr\BooleanNot
		) {
			$test = $expr->left->expr;
		} else {
			return null;
		}

		if (
			!$test instanceof Expr\Isset_
			|| count($test->vars) !== 1
			|| !$expr->right instanceof Expr\Assign
			|| !$test->vars[0] instanceof Expr\Variable
			|| !$expr->right->var instanceof Expr\Variable
			|| !is_string($test->vars[0]->name)
			|| $test->vars[0]->name !== $expr->right->var->name
			|| !isset($names[$test->vars[0]->name])
		) {
			return null;
		}

		return $test->vars[0]->name;
	}

}
