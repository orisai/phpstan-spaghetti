<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Summary;

use OriPhpstan\Spaghetti\Typing\OnceFlags;
use PhpParser\Node\Expr;
use PHPStan\Analyser\Scope;
use function in_array;

/**
 * An unguarded top-level read of an included file of a variable neither the context nor the scope certainly defines.
 */
final class RequirementRead
{

	/**
	 * @param array<string, array{mixed, bool}> $entry the context's variables, whether each is certain
	 * @param list<string> $onceTargets
	 * @return bool|null whether the variable is certainly undefined, null for no such read
	 */
	public static function of(
		Expr\Variable $node,
		string $name,
		Scope $scope,
		array $entry,
		array $onceTargets
	): ?bool
	{
		if (
			$name === 'this'
			|| in_array($name, Scope::SUPERGLOBAL_VARIABLES, true)
			|| ($entry[$name][1] ?? false)
			|| $scope->isInExpressionAssign($node)
			|| $scope->isUndefinedExpressionAllowed($node)
			|| in_array($name, $scope->getDefinedVariables(), true)
		) {
			return null;
		}

		return !in_array($name, $scope->getMaybeDefinedVariables(), true)
			&& !OnceFlags::mayHaveRunUnresolved($scope, $onceTargets);
	}

}
