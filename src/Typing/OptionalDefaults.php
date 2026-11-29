<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Typing;

use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use function count;
use function is_string;
use function preg_match_all;

/**
 * A top-level default of an optional input (`$x = $x ?? D;`, `$x ??= D;`, `if (!isset($x)) { $x = D; }`) is followed
 * by a marker giving the variable its declared type with the default's: PHPStan reads a possibly undefined variable at
 * the top level as mixed, so the default alone would leave it mixed.
 */
final class OptionalDefaults
{

	public const Attribute = 'orisai.spaghetti.defaulted';

	/**
	 * @return array<string, true>
	 */
	public static function declaredIn(string $header): array
	{
		preg_match_all('~@(?:phpstan-)?var-optional\s[^\n]*?\$(\w+)~', $header, $matches);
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
			$default = self::defaultOf($stmt, $names);
			if ($default === null) {
				continue;
			}

			$anchor = $stmt->getEndTokenPos() + 1;
			$marked[] = new SeedStatement(Seed::Defaulted, [
				'startLine' => $stmt->getEndLine(),
				'endLine' => $stmt->getEndLine(),
				'startTokenPos' => $anchor,
				'endTokenPos' => $anchor - 1,
				SeedVisitor::SyntheticAttribute => true,
				self::Attribute => $default,
			]);
		}

		return $marked;
	}

	/**
	 * @param array<string, true> $names
	 * @return array{string, Expr}|null
	 */
	private static function defaultOf(Stmt $stmt, array $names): ?array
	{
		if ($stmt instanceof Stmt\Expression) {
			$expr = $stmt->expr;
			if ($expr instanceof Expr\AssignOp\Coalesce) {
				$name = self::name($expr->var, $names);

				return $name !== null ? [$name, $expr->expr] : null;
			}

			if ($expr instanceof Expr\Assign && $expr->expr instanceof Expr\BinaryOp\Coalesce) {
				$name = self::name($expr->var, $names);

				return $name !== null && $name === self::name($expr->expr->left, $names)
					? [$name, $expr->expr->right]
					: null;
			}

			return null;
		}

		if (
			!$stmt instanceof Stmt\If_
			|| $stmt->elseifs !== []
			|| $stmt->else !== null
			|| count($stmt->stmts) !== 1
			|| !$stmt->cond instanceof Expr\BooleanNot
			|| !$stmt->cond->expr instanceof Expr\Isset_
			|| count($stmt->cond->expr->vars) !== 1
		) {
			return null;
		}

		$name = self::name($stmt->cond->expr->vars[0], $names);
		$assign = $stmt->stmts[0];
		if (
			$name === null
			|| !$assign instanceof Stmt\Expression
			|| !$assign->expr instanceof Expr\Assign
			|| self::name($assign->expr->var, $names) !== $name
		) {
			return null;
		}

		return [$name, $assign->expr->expr];
	}

	/**
	 * @param array<string, true> $names
	 */
	private static function name(Expr $expr, array $names): ?string
	{
		return $expr instanceof Expr\Variable && is_string($expr->name) && isset($names[$expr->name])
			? $expr->name
			: null;
	}

}
