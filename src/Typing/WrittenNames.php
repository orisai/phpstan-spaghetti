<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Typing;

use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\ParametersAcceptor;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Type\Constant\ConstantIntegerType;
use PHPStan\Type\Type;
use function array_keys;
use function array_values;
use function count;
use function parse_str;
use function strtolower;
use const EXTR_IF_EXISTS;
use const EXTR_OVERWRITE;
use const EXTR_REFS;
use const EXTR_SKIP;

/**
 * The names a use of variables by name has, by PHPStan's types: exact where the type of the name is a finite set of
 * constants.
 */
final class WrittenNames
{

	private const MaxNames = 32;

	private ReflectionProvider $reflectionProvider;

	public function __construct(ReflectionProvider $reflectionProvider)
	{
		$this->reflectionProvider = $reflectionProvider;
	}

	/**
	 * The variables of the scope a write by name (ByNameWrites) may define.
	 *
	 * @param CallLike|null $call the call that may take the target by reference
	 * @return list<string>|null null for any
	 */
	public function of(Expr $write, ?CallLike $call, int $argument, Scope $scope): ?array
	{
		if ($call !== null && !$this->mayTakeByReference($call, $argument, $scope)) {
			return [];
		}

		if ($write instanceof Variable) {
			return $write->name instanceof Expr ? self::named($scope->getType($write->name)) : null;
		}

		if ($write instanceof ArrayDimFetch) {
			// In a function a key of $GLOBALS is no variable of the scope.
			if ($scope->getFunction() !== null || $scope->isInAnonymousFunction()) {
				return [];
			}

			return $write->dim !== null ? self::named($scope->getType($write->dim)) : null;
		}

		if (!$write instanceof FuncCall || !$write->name instanceof Name) {
			return null;
		}

		$args = $write->getArgs();
		$function = strtolower($write->name->getLast());
		if (!isset($args[0]) || $args[0]->unpack || $args[0]->name !== null) {
			return null;
		}

		$type = $scope->getType($args[0]->value);
		if ($function === 'extract') {
			return self::keepsKeys($args[1] ?? null, $scope) ? self::keys($type) : null;
		}

		if ($function !== 'parse_str' && $function !== 'mb_parse_str') {
			return null;
		}

		$names = [];
		$strings = self::named($type);
		foreach ($strings ?? [] as $string) {
			parse_str($string, $parsed);
			foreach (array_keys($parsed) as $name) {
				$names[] = (string) $name;
			}
		}

		return $strings !== null ? $names : null;
	}

	/**
	 * @return list<string>|null the variables a name of the type may name, null for any
	 */
	public static function named(Type $name): ?array
	{
		$strings = $name->toString()->getConstantStrings();
		if ($strings === [] || count($strings) > self::MaxNames || !$name->isConstantScalarValue()->yes()) {
			return null;
		}

		$names = [];
		foreach ($strings as $string) {
			$names[] = $string->getValue();
		}

		return $names;
	}

	/**
	 * @return list<string>|null the keys an array of the type may have, null for any
	 */
	public static function keys(Type $type): ?array
	{
		$arrays = $type->getConstantArrays();
		if ($arrays === [] || count($arrays) > self::MaxNames || !$type->isConstantArray()->yes()) {
			return null;
		}

		$names = [];
		foreach ($arrays as $array) {
			foreach ($array->getKeyTypes() as $key) {
				$names[(string) $key->getValue()] = (string) $key->getValue();
			}
		}

		return array_values($names);
	}

	/**
	 * Whether the flags of extract() name each variable by its key.
	 */
	private static function keepsKeys(?Arg $flags, Scope $scope): bool
	{
		if ($flags === null) {
			return true;
		}

		$type = !$flags->unpack && $flags->name === null ? $scope->getType($flags->value) : null;
		$mode = $type instanceof ConstantIntegerType ? $type->getValue() & ~EXTR_REFS : null;

		return $mode === EXTR_OVERWRITE || $mode === EXTR_SKIP || $mode === EXTR_IF_EXISTS;
	}

	private function mayTakeByReference(CallLike $call, int $argument, Scope $scope): bool
	{
		$variants = $this->variants($call, $scope);
		foreach ($variants ?? [] as $variant) {
			$parameters = $variant->getParameters();
			$last = count($parameters) - 1;
			$parameter = $parameters[$argument] ?? ($last >= 0 && $parameters[$last]->isVariadic() ? $parameters[$last] : null);
			if ($parameter !== null && !$parameter->passedByReference()->no()) {
				return true;
			}
		}

		foreach ($call->getRawArgs() as $arg) {
			if ($arg instanceof Arg && ($arg->unpack || $arg->name !== null)) {
				return true;
			}
		}

		return $variants === null;
	}

	/**
	 * @return array<ParametersAcceptor>|null null where the callee is not known
	 */
	private function variants(CallLike $call, Scope $scope): ?array
	{
		if ($call instanceof FuncCall) {
			return $call->name instanceof Name && $this->reflectionProvider->hasFunction($call->name, $scope)
				? $this->reflectionProvider->getFunction($call->name, $scope)->getVariants()
				: null;
		}

		$method = null;
		if (($call instanceof MethodCall || $call instanceof NullsafeMethodCall) && $call->name instanceof Identifier) {
			$method = $scope->getMethodReflection($scope->getType($call->var), $call->name->toString());
		} elseif ($call instanceof StaticCall && $call->class instanceof Name && $call->name instanceof Identifier) {
			$method = $scope->getMethodReflection($scope->resolveTypeByName($call->class), $call->name->toString());
		} elseif ($call instanceof New_ && $call->class instanceof Name) {
			$class = $scope->resolveTypeByName($call->class)->getClassReflection();
			if ($class !== null && $class->hasConstructor()) {
				$method = $class->getConstructor();
			}
		}

		return $method !== null ? $method->getVariants() : null;
	}

}
