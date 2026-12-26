<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Summary;

use OriPhpstan\Spaghetti\Typing\OnceFlags;
use PHPStan\Analyser\Scope;
use PHPStan\Type\Type;
use function array_keys;
use function array_map;
use function in_array;

/**
 * @phpstan-type TypedVariables array<string, array{Type, bool}>
 */
final class ScopeVariables
{

	/**
	 * @param list<string> $flags
	 * @param array<string, true>|null $reads the variables wanted besides the flags, null: all
	 * @return TypedVariables
	 */
	public static function of(Scope $scope, array $flags, ?array $reads = null): array
	{
		$variables = [];
		foreach ($scope->getDefinedVariables() as $name) {
			if (
				($reads === null || isset($reads[$name]))
				&& !in_array($name, Scope::SUPERGLOBAL_VARIABLES, true)
			) {
				$variables[$name] = [$scope->getVariableType($name), true];
			}
		}

		foreach ($scope->getMaybeDefinedVariables() as $name) {
			if (
				($reads === null || isset($reads[$name]))
				&& !in_array($name, Scope::SUPERGLOBAL_VARIABLES, true)
			) {
				$variables[$name] = [$scope->getVariableType($name), false];
			}
		}

		if (
			(
				$reads === null
				|| isset($reads['this'])
			)
			&& $scope->isInClass()
			&& $scope->hasVariableType('this')->yes()
		) {
			$variables['this'] = [$scope->getVariableType('this'), true];
		}

		foreach ($flags as $flag) {
			$variables[OnceFlags::variableName($flag)] = [$scope->getType(OnceFlags::expression($flag)), true];
		}

		return $variables;
	}

	/**
	 * The names of a map by variable: PHP makes the key of a numeric name an int.
	 *
	 * @param array<string, mixed> $variables
	 * @return list<string>
	 */
	public static function names(array $variables): array
	{
		return array_map('strval', array_keys($variables));
	}

}
