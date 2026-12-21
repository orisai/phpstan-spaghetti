<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Summary;

use OriPhpstan\Spaghetti\Seam\Effects\ReadVariables;
use OriPhpstan\Spaghetti\Typing\OnceFlags;
use PhpParser\Node\Expr;
use PHPStan\Analyser\Scope;
use function in_array;

/**
 * An unguarded top-level read of an included file that the includer must define: the context does not certainly define
 * the variable, the scope does not define it, and the value the includer passes may reach the read.
 */
final class RequirementRead
{

	/**
	 * @param array<string, array{mixed, bool}> $entry the context's variables, whether each is certain
	 * @param list<string> $onceTargets
	 * @param array<int, int> $undefinedReads what may reach each read the variable may be undefined at (`ReadVariables`)
	 * @param bool $typedWrite whether PHPStan saw the file write the variable, a by-reference argument written back too
	 * @return bool|null whether the requirement is certain, null for no requirement
	 */
	public static function of(
		Expr\Variable $node,
		string $name,
		Scope $scope,
		array $entry,
		array $onceTargets,
		array $undefinedReads,
		bool $typedWrite
	): ?bool
	{
		$reach = $undefinedReads[$node->getStartFilePos()] ?? ReadVariables::Passed;
		if (
			$name === 'this'
			|| in_array($name, Scope::SUPERGLOBAL_VARIABLES, true)
			|| ($entry[$name][1] ?? false)
			|| ($reach & ReadVariables::Passed) === 0
			|| $scope->isInExpressionAssign($node)
			|| $scope->isUndefinedExpressionAllowed($node)
			|| in_array($name, $scope->getDefinedVariables(), true)
		) {
			return null;
		}

		$maybe = in_array($name, $scope->getMaybeDefinedVariables(), true);
		$unresolved = OnceFlags::mayHaveRunUnresolved($scope, $onceTargets);
		// Defined by the file itself on some paths: its own possibly undefined read, PHPStan's to report.
		$written = ($reach & ReadVariables::Written) !== 0 || ($typedWrite && ($reach & ReadVariables::Argument) !== 0);
		if ($maybe && ($written || (!isset($entry[$name]) && !$unresolved))) {
			return null;
		}

		return !$maybe && !$unresolved;
	}

	/**
	 * Whether the read may see the variable undefined by the file's own unset(), where PHPStan's report is the file's.
	 *
	 * @param array<int, int> $undefinedReads
	 */
	public static function mayBeUnset(Expr\Variable $node, array $undefinedReads): bool
	{
		return (($undefinedReads[$node->getStartFilePos()] ?? 0) & ReadVariables::Unset) !== 0;
	}

}
