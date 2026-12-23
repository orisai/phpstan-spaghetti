<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Typing;

use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\Scalar\String_;
use PHPStan\Analyser\Scope;
use PHPStan\TrinaryLogic;
use PHPStan\Type\Constant\ConstantBooleanType;
use PHPStan\Type\TypeCombinator;
use function array_map;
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

	/** The variables PHP defines for the script in the global scope, each with a flag of whether it is there. */
	public const Arguments = ['argc', 'argv'];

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
	 * The flag of a variable of Arguments.
	 */
	public static function argument(string $name): string
	{
		return "\0" . $name;
	}

	/**
	 * @return list<string>
	 */
	public static function argumentFlags(): array
	{
		return array_map([self::class, 'argument'], self::Arguments);
	}

	/**
	 * Whether a write that does not name its variable may have defined this one on the path: the flag is true after one
	 * that may define any, the names after one of known names.
	 *
	 * @param list<string> $onceTargets
	 */
	public static function mayBeDefinedByName(Scope $scope, array $onceTargets, string $name): bool
	{
		if (!in_array(self::Unresolved, $onceTargets, true)) {
			return false;
		}

		$type = $scope->getType(self::expression(self::Unresolved));
		if ($type->isFalse()->yes()) {
			return false;
		}

		$written = TypeCombinator::remove($type, new ConstantBooleanType(false));
		if (!$written->isString()->yes() || !$written->isConstantScalarValue()->yes()) {
			return true;
		}

		foreach ($written->getConstantStrings() as $string) {
			if ($string->getValue() === $name) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the scope has the variable: PHPStan's answer, and PHP's own definition of `$argc` and `$argv`.
	 *
	 * @param list<string> $onceTargets
	 */
	public static function certaintyOf(Scope $scope, array $onceTargets, string $name): TrinaryLogic
	{
		// After an include any variable may exist for PHPStan; only the variables the scope knows count.
		if (in_array($name, $scope->getDefinedVariables(), true)) {
			return TrinaryLogic::createYes();
		}

		$known = in_array($name, $scope->getMaybeDefinedVariables(), true)
			? TrinaryLogic::createMaybe()
			: TrinaryLogic::createNo();
		$argument = self::argument($name);
		if (
			!in_array($name, self::Arguments, true)
			|| !in_array($argument, $onceTargets, true)
			|| $scope->getFunction() !== null
			|| $scope->isInAnonymousFunction()
		) {
			return $known;
		}

		return $known->or($scope->getType(self::expression($argument))->isTrue());
	}

	public static function expression(string $file): Expr
	{
		return new StaticCall(new FullyQualified(Seed::class), Seed::Included, [new Arg(new String_($file))]);
	}

}
