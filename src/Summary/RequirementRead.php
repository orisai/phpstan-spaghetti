<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Summary;

use OriPhpstan\Spaghetti\Typing\OnceFlags;
use PhpParser\Node\Expr;
use PHPStan\Analyser\Scope;
use function in_array;

/**
 * An unguarded top-level read of an included file that the includer must define: neither the context nor the scope
 * certainly defines the variable, and the value the includer passes may reach the read.
 */
final class RequirementRead
{

	/**
	 * @param array<string, array{mixed, bool}> $entry the context's variables, whether each is certain
	 * @param list<string> $onceTargets
	 * @param array<int, true> $ownReads the reads the value the includer passes does not reach (`ReadVariables`)
	 * @param array<int, true> $byNameReads the reads a write by name may have defined the variable for (`ReadVariables`)
	 * @return bool|null whether the requirement is certain, null for no requirement
	 */
	public static function of(
		Expr\Variable $node,
		string $name,
		Scope $scope,
		array $entry,
		array $onceTargets,
		array $ownReads,
		array $byNameReads
	): ?bool
	{
		if (
			$name === 'this'
			|| in_array($name, Scope::SUPERGLOBAL_VARIABLES, true)
			|| ($entry[$name][1] ?? false)
			|| isset($ownReads[$node->getStartFilePos()])
			|| $scope->isInExpressionAssign($node)
			|| $scope->isUndefinedExpressionAllowed($node)
			|| in_array($name, $scope->getDefinedVariables(), true)
		) {
			return null;
		}

		return !in_array($name, $scope->getMaybeDefinedVariables(), true)
			&& !isset($byNameReads[$node->getStartFilePos()])
			&& !OnceFlags::mayHaveRunUnresolved($scope, $onceTargets);
	}

}
