<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Typing;

use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Variable;
use PHPStan\Analyser\Scope;
use PHPStan\Type\ExpressionTypeResolverExtension;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use function is_string;

/**
 * A guarded read of an optional input that keeps the value it entered the file with, which PHPStan reads as mixed,
 * has the declared type: a variable a guard left certainly defined, and the forms giving the input a default.
 */
final class OptionalReadTypeExtension implements ExpressionTypeResolverExtension
{

	/** @var array<string, Expr> by variable, PHPStan keeping its key in the scope on the node */
	private array $entered = [];

	public function getType(Expr $expr, Scope $scope): ?Type
	{
		if ($expr instanceof Variable) {
			if (!is_string($expr->name) || !$scope->hasVariableType($expr->name)->yes()) {
				return null;
			}

			$declared = $this->declared($expr->name, $scope);

			return $declared !== null
				? TypeCombinator::intersect($declared, $scope->getVariableType($expr->name))
				: null;
		}

		$default = OptionalDefaults::defaultIn($expr);
		if ($default === null) {
			return null;
		}

		[$name, $value, $truthy] = $default;
		if ($scope->hasVariableType($name)->yes()) {
			return null;
		}

		$declared = $this->declared($name, $scope);
		if ($declared === null) {
			return null;
		}

		return TypeCombinator::union(
			$truthy ? TypeCombinator::removeFalsey($declared) : TypeCombinator::removeNull($declared),
			$scope->getType($value),
		);
	}

	private function declared(string $name, Scope $scope): ?Type
	{
		$entered = $this->entered[$name] ??= OptionalDefaults::entered($name);

		return $scope->hasExpressionType($entered)->yes() ? $scope->getType($entered) : null;
	}

}
