<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Summary;

use OriPhpstan\Spaghetti\Typing\OnceFlags;
use PHPStan\Analyser\Scope;
use PHPStan\Type\Type;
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
		foreach ($variables as $name => $variable) {
			if (isset($reads[$name]) || $name === 'this' || OnceFlags::fileOf((string) $name) !== null) {
				$readable[$name] = $variable;
			}
		}

		return $readable;
	}

}
