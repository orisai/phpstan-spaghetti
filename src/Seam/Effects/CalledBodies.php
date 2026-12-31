<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Seam\Effects;

use Closure;
use OriPhpstan\Trace\Dispatch\ArgumentPassing;
use OriPhpstan\Trace\Facts\VariableEffects;
use OriPhpstan\Trace\Summary\MethodSummaries;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\ExtendedMethodReflection;
use PHPStan\Reflection\FunctionReflection;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use function array_values;
use function count;
use function explode;
use function ltrim;
use function strpos;
use function strtolower;

/**
 * The bodies a call runs, as the callee is declared: its own and those of the closures and literal names of functions
 * and methods it is given as callbacks.
 *
 * @phpstan-type Body array{string|null, Function_|ClassMethod|Expr\Closure|ArrowFunction, ClassReflection|null}
 */
final class CalledBodies
{

	private ReflectionProvider $reflectionProvider;

	private ArgumentPassing $passing;

	private MethodSummaries $summaries;

	public function __construct(ReflectionProvider $reflectionProvider, MethodSummaries $summaries)
	{
		$this->reflectionProvider = $reflectionProvider;
		$this->passing = new ArgumentPassing($reflectionProvider);
		$this->summaries = $summaries;
	}

	/**
	 * @param VariableEffects $effects the facts of the body making the call
	 * @param Closure(Expr): list<ClassReflection> $receiversOf the classes an object may have
	 * @param Closure(string): void $read told the file of each declaration read
	 * @return list<Body> each the file (null: the caller's), the body and the class of its code; none of a callee
	 *     without a body or not known
	 */
	public function of(
		CallLike $call,
		VariableEffects $effects,
		?ClassReflection $lexicalClass,
		Closure $receiversOf,
		Closure $read
	): array
	{
		$callees = $call instanceof FuncCall && $call->name instanceof Expr
			? []
			: $this->calleesOf($call, $effects, $lexicalClass, $receiversOf, $read);
		$bodies = [];
		foreach ($callees as $callee) {
			$bodies[] = $this->bodyOf($callee);
		}

		foreach (self::callables($call, $callees, $effects) as $callable) {
			if ($callable instanceof Expr\Closure || $callable instanceof ArrowFunction) {
				$bodies[] = [null, $callable, $lexicalClass];

				continue;
			}

			$named = self::callOf($callable);
			$called = $named !== null
				? $this->calleesOf($named, $effects, $lexicalClass, $receiversOf, $read)
				: [];
			foreach ($called as $callee) {
				$bodies[] = $this->bodyOf($callee);
			}
		}

		$known = [];
		foreach ($bodies as $body) {
			if ($body !== null) {
				$known[] = $body;
			}
		}

		return $known;
	}

	/**
	 * Whether the expression is a closure or a literal name of a function or a method of a class.
	 */
	public static function isLiteral(Expr $callable): bool
	{
		return $callable instanceof Expr\Closure
			|| $callable instanceof ArrowFunction
			|| ($callable instanceof String_ || $callable instanceof Array_
				? !(self::callOf($callable) ?? new MethodCall($callable, '')) instanceof MethodCall
				: false);
	}

	/**
	 * What the call runs besides its callee, or in place of it.
	 *
	 * @param list<FunctionReflection|ExtendedMethodReflection> $callees
	 * @return list<Expr>
	 */
	private static function callables(CallLike $call, array $callees, VariableEffects $effects): array
	{
		$callables = [];
		if ($call instanceof FuncCall && $call->name instanceof Expr) {
			$callables = $call->name instanceof Variable
				? ScriptTypes::valuesOf($call->name, $effects)
				: [$call->name];
		}

		foreach (array_values($call->getRawArgs()) as $position => $arg) {
			if (!$arg instanceof Arg || $arg->unpack) {
				continue;
			}

			$value = $arg->value;
			if (
				$value instanceof Expr\Closure
				|| $value instanceof ArrowFunction
				|| (($value instanceof String_ || $value instanceof Array_) && self::takesCallable(
					$callees,
					$arg,
					$position,
				))
			) {
				$callables[] = $value;
			}
		}

		return $callables;
	}

	/**
	 * @param list<FunctionReflection|ExtendedMethodReflection> $callees
	 */
	private static function takesCallable(array $callees, Arg $arg, int $position): bool
	{
		foreach (self::parametersOf($callees, $arg, $position) as $type) {
			if (TypeCombinator::removeNull($type)->isCallable()->yes()) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The types of the parameters the argument is given to.
	 *
	 * @param list<FunctionReflection|ExtendedMethodReflection> $callees
	 * @return list<Type>
	 */
	public static function parametersOf(array $callees, Arg $arg, int $position): array
	{
		$types = [];
		foreach ($callees as $callee) {
			foreach ($callee->getVariants() as $variant) {
				foreach ($variant->getParameters() as $i => $parameter) {
					$isGiven = $arg->name !== null
						? $parameter->getName() === $arg->name->toString()
						: $i === $position || ($i < $position && $parameter->isVariadic());
					if ($isGiven) {
						$types[] = $parameter->getType();
					}
				}
			}
		}

		return $types;
	}

	/**
	 * The call of what the literal names: `'function'`, `'Class::method'`, `['Class', 'method']` or `[$object, 'method']`.
	 *
	 * @return FuncCall|StaticCall|MethodCall|null
	 */
	public static function callOf(Expr $callable): ?CallLike
	{
		if ($callable instanceof String_) {
			$name = ltrim($callable->value, '\\');
			if ($name === '') {
				return null;
			}

			$parts = explode('::', $name, 2);

			return isset($parts[1]) && $parts[0] !== ''
				? new StaticCall(new FullyQualified($parts[0]), new Identifier($parts[1]))
				: new FuncCall(new FullyQualified($name));
		}

		if (!$callable instanceof Array_ || count($callable->items) !== 2) {
			return null;
		}

		$object = $callable->items[0]->value;
		$method = $callable->items[1]->value;
		if (!$method instanceof String_ || $method->value === '' || strpos($method->value, '::') !== false) {
			return null;
		}

		if ($object instanceof String_) {
			$class = ltrim($object->value, '\\');

			return $class !== ''
				? new StaticCall(new FullyQualified($class), new Identifier($method->value))
				: null;
		}

		return $object instanceof ClassConstFetch
			&& $object->class instanceof Name
			&& $object->name instanceof Identifier
			&& strtolower($object->name->name) === 'class'
				? new StaticCall($object->class, new Identifier($method->value))
				: new MethodCall($object, new Identifier($method->value));
	}

	/**
	 * The functions and methods the call names, none of one not known.
	 *
	 * @param Closure(Expr): list<ClassReflection> $receiversOf
	 * @param Closure(string): void $read
	 * @return list<FunctionReflection|ExtendedMethodReflection>
	 */
	public function calleesOf(
		CallLike $call,
		VariableEffects $effects,
		?ClassReflection $lexicalClass,
		Closure $receiversOf,
		Closure $read
	): array
	{
		if ($call instanceof FuncCall && $call->name instanceof Name && $effects->callOf($call) === null) {
			return $this->functionOf($call->name, $read);
		}

		$receivers = $call instanceof MethodCall || $call instanceof Expr\NullsafeMethodCall
			? $receiversOf($call->var)
			: [null];
		$callees = [];
		foreach ($receivers as $receiver) {
			$callee = $this->passing->callee(
				$call,
				$effects,
				$lexicalClass,
				static fn (Expr $object): ?ClassReflection => $receiver,
				$read,
			);
			if ($callee !== null && $callee !== false) {
				$callees[] = $callee;
			}
		}

		return $callees;
	}

	/**
	 * @param Closure(string): void $read
	 * @return list<FunctionReflection>
	 */
	private function functionOf(Name $name, Closure $read): array
	{
		if (!$this->reflectionProvider->hasFunction($name, null)) {
			return [];
		}

		$function = $this->reflectionProvider->getFunction($name, null);
		$file = $function->getFileName();
		if ($file !== null) {
			$read($file);
		}

		return [$function];
	}

	/**
	 * @param FunctionReflection|ExtendedMethodReflection $callee
	 * @return Body|null
	 */
	public function bodyOf($callee): ?array
	{
		$body = $this->summaries->bodyOf($callee);

		return $body !== null
			? [$body[0], $body[1], $callee instanceof FunctionReflection ? null : $callee->getDeclaringClass()]
			: null;
	}

}
