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
	 * @param list<string> $onceTargets
	 * @return TypedVariables
	 */
	public static function of(Scope $scope, array $onceTargets): array
	{
		$variables = [];
		foreach ($scope->getDefinedVariables() as $name) {
			if (!in_array($name, Scope::SUPERGLOBAL_VARIABLES, true)) {
				$variables[$name] = [$scope->getVariableType($name), true];
			}
		}

		foreach ($scope->getMaybeDefinedVariables() as $name) {
			if (!in_array($name, Scope::SUPERGLOBAL_VARIABLES, true)) {
				$variables[$name] = [$scope->getVariableType($name), false];
			}
		}

		if ($scope->isInClass() && $scope->hasVariableType('this')->yes()) {
			$variables['this'] = [$scope->getVariableType('this'), true];
		}

		foreach ($onceTargets as $target) {
			$variables[OnceFlags::variableName($target)] = [$scope->getType(OnceFlags::expression($target)), true];
		}

		return $variables;
	}

	/**
	 * @template T
	 * @param array<string, T> $variables
	 * @param array<string, true>|null $reads
	 * @return array<string, T>
	 */
	public static function readable(array $variables, ?array $reads): array
	{
		if ($reads === null) {
			return $variables;
		}

		$readable = [];
		foreach (self::names($variables) as $name) {
			if (isset($reads[$name]) || $name === 'this' || OnceFlags::fileOf($name) !== null) {
				$readable[$name] = $variables[$name];
			}
		}

		return $readable;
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
