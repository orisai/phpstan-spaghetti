<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Typing;

use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\Scalar\String_;
use PHPStan\Analyser\Scope;
use function in_array;
use function strlen;
use function strpos;
use function substr;

/**
 * Whether a file was included on the path is the type of Seed::included('<file>') in the scope, and travels between
 * files as a variable of a name no PHP variable can have.
 */
final class OnceFlags
{

	public const Unresolved = "\0unresolved";

	private const Prefix = "\0included:";

	public static function variableName(string $file): string
	{
		return self::Prefix . $file;
	}

	public static function fileOf(string $variableName): ?string
	{
		return strpos($variableName, self::Prefix) === 0 ? substr($variableName, strlen(self::Prefix)) : null;
	}

	/**
	 * @param list<string> $onceTargets
	 */
	public static function mayHaveRunUnresolved(Scope $scope, array $onceTargets): bool
	{
		return in_array(self::Unresolved, $onceTargets, true)
			&& !$scope->getType(self::expression(self::Unresolved))->isFalse()->yes();
	}

	public static function expression(string $file): Expr
	{
		return new StaticCall(new FullyQualified(Seed::class), Seed::Included, [new Arg(new String_($file))]);
	}

}
