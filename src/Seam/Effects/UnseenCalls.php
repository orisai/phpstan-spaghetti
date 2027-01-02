<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Seam\Effects;

use Closure;
use OriPhpstan\Trace\Facts\Reason;
use OriPhpstan\Trace\Facts\VariableEffects;
use OriPhpstan\Trace\Hierarchy\Finality;
use OriPhpstan\Trace\Hierarchy\FinalityAnswer;
use OriPhpstan\Trace\Summary\BodyNodes;
use OriPhpstan\Trace\Summary\MethodSummaries;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\InterpolatedString;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Echo_;
use PhpParser\Node\Stmt\Function_;
use PHPStan\Php\PhpVersion;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\ExtendedMethodReflection;
use PHPStan\Reflection\FunctionReflection;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Type\MixedType;
use PHPStan\Type\NeverType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\StringType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use ReflectionClass;
use stdClass;
use Throwable;
use function array_keys;
use function array_shift;
use function array_values;
use function count;
use function implode;
use function in_array;
use function strtolower;

/**
 * What the calls of a file run that CalledBodies does not show, so that it may use any global variable; nothing unless
 * the option asks for it.
 *
 * @phpstan-type Place array{string, int}
 * @phpstan-type Called list<array{string, Body}>
 * @phpstan-type Direct array{Called, list<Place>, list<string>}
 * @phpstan-import-type Body from CalledBodies
 */
final class UnseenCalls
{

	/** A call of the top level whose callee is not known to be one body. */
	public const Unknown = 2;

	/** The same in a body. */
	public const UnknownInBody = 3;

	/** A body calls one deeper than followed. */
	public const TooDeep = 4;

	/** An object with a method for it is converted to a string. */
	public const Converted = 5;

	/** A body includes a file or evaluates code. */
	public const Included = 6;

	private const Depth = CalledGlobals::Depth;

	private CalledBodies $called;

	private BodyTypes $types;

	private MethodSummaries $summaries;

	private Finality $finality;

	private ReflectionProvider $reflectionProvider;

	private int $phpVersionId;

	private bool $unseen;

	/** @var array<string, Direct> by body and class: the bodies it calls with their files, the places, the dependencies */
	private array $bodies = [];

	public function __construct(
		CalledBodies $called,
		BodyTypes $types,
		MethodSummaries $summaries,
		Finality $finality,
		ReflectionProvider $reflectionProvider,
		PhpVersion $phpVersion,
		bool $unseen
	)
	{
		$this->called = $called;
		$this->types = $types;
		$this->summaries = $summaries;
		$this->finality = $finality;
		$this->reflectionProvider = $reflectionProvider;
		$this->phpVersionId = $phpVersion->getVersionId();
		$this->unseen = $unseen;
	}

	/**
	 * By one call of the file's top level.
	 *
	 * @param Closure(Expr): list<ClassReflection> $receiversOf the classes of the objects whose methods are followed
	 * @param Closure(string): void $read told what the answer rests on (Dependencies)
	 * @return list<Place> each the file and the kind
	 */
	public function ofCall(
		string $file,
		CallLike $call,
		VariableEffects $effects,
		Closure $receiversOf,
		Closure $read
	): array
	{
		if (!$this->unseen) {
			return [];
		}

		$typesOf = $this->types->ofTopLevel($file, $effects, $read);
		[$called, $places] = $this->run($file, $call, $effects, null, $receiversOf, $typesOf, self::Unknown, $read);

		return [...$places, ...$this->follow($called, $read)];
	}

	/**
	 * By all the file's top level runs.
	 *
	 * @param Closure(Expr): list<ClassReflection> $receiversOf
	 * @param Closure(string): void $read
	 * @return list<Place>
	 */
	public function ofTopLevel(string $file, VariableEffects $effects, Closure $receiversOf, Closure $read): array
	{
		if (!$this->unseen) {
			return [];
		}

		[$called, $places] = $this->direct(
			$file,
			$effects,
			null,
			$receiversOf,
			$this->types->ofTopLevel($file, $effects, $read),
			self::Unknown,
			$read,
		);

		return [...$places, ...$this->follow($called, $read)];
	}

	/**
	 * By the file's top level and the functions it declares there.
	 *
	 * @param Closure(Expr, VariableEffects): list<ClassReflection> $classesOf
	 * @param Closure(string): void $read
	 * @return list<Place>
	 */
	public function ofFile(string $file, Closure $classesOf, Closure $read): array
	{
		$script = $this->unseen ? $this->summaries->scriptNode($file) : null;
		if ($script === null) {
			return [];
		}

		$effects = VariableEffects::of($script, $this->phpVersionId);
		$places = $this->ofTopLevel(
			$file,
			$effects,
			static fn (Expr $object): array => $classesOf($object, $effects),
			$read,
		);
		$left = $effects->declarations();
		while ($left !== []) {
			$declaration = array_shift($left);
			if ($declaration->getClass() !== null) {
				continue;
			}

			$body = $declaration->effects();
			[$called, $direct] = $this->ofBody($file, $body, null, $read);
			$places = [...$places, ...$direct, ...$this->follow($called, $read)];
			$left = [...$left, ...$body->declarations()];
		}

		return $places;
	}

	/**
	 * The objects the top level converts to a string by a method of theirs.
	 *
	 * @param Closure(string): void $read
	 * @return list<Expr>
	 */
	public function conversionsOf(string $file, VariableEffects $effects, Closure $read): array
	{
		return $this->unseen
			? $this->conversions(
				$effects,
				null,
				static fn (Expr $object): array => [],
				$this->types->ofTopLevel($file, $effects, $read),
				$read,
			)
			: [];
	}

	/**
	 * The nearest first, so each body is met as few calls deep as it is.
	 *
	 * @param Called $called
	 * @param Closure(string): void $read
	 * @return list<Place>
	 */
	private function follow(array $called, Closure $read): array
	{
		$places = [];
		$seen = [];
		for ($depth = 1; $called !== []; $depth++) {
			$next = [];
			foreach ($called as [$from, [$file, $node, $class]]) {
				$in = $file ?? $from;
				$key = self::keyOf($in, $node, $class);
				if (isset($seen[$key])) {
					continue;
				}

				if ($depth > self::Depth) {
					$places[] = [$from, self::TooDeep];

					continue;
				}

				$seen[$key] = true;
				[$bodies, $direct] = $this->ofNode($in, $node, $class, $read);
				$places = [...$places, ...$direct];
				$next = [...$next, ...$bodies];
			}

			$called = $next;
		}

		return $places;
	}

	/**
	 * @param Function_|ClassMethod|Expr\Closure|ArrowFunction $node
	 */
	private static function keyOf(string $file, $node, ?ClassReflection $class): string
	{
		// The class of an object made there is final whatever its declaration says.
		$of = $class !== null ? $class->getName() . ($class->isFinalByKeyword() ? ':final' : '') : '';

		return implode(':', [$file, $node->getStartFilePos(), $of]);
	}

	/**
	 * @param Function_|ClassMethod|Expr\Closure|ArrowFunction $node
	 * @param Closure(string): void $read
	 * @return array{Called, list<Place>}
	 */
	private function ofNode(string $file, $node, ?ClassReflection $class, Closure $read): array
	{
		$key = self::keyOf($file, $node, $class);
		if (!isset($this->bodies[$key])) {
			$dependencies = [$file => true];
			[$called, $places] = $this->ofBody(
				$file,
				VariableEffects::of($node, $this->phpVersionId),
				$class,
				static function (string $dependency) use (&$dependencies): void {
					$dependencies[$dependency] = true;
				},
			);
			$this->bodies[$key] = [$called, $places, array_keys($dependencies)];
		}

		[$called, $places, $dependencies] = $this->bodies[$key];
		foreach ($dependencies as $dependency) {
			$read($dependency);
		}

		return [$called, $places];
	}

	/**
	 * @param Closure(string): void $read
	 * @return array{Called, list<Place>}
	 */
	private function ofBody(string $file, VariableEffects $effects, ?ClassReflection $class, Closure $read): array
	{
		$receiversOf = static fn (Expr $object): array => $class !== null
			&& $object instanceof Variable
			&& $object->name === 'this'
				? [$class]
				: [];
		[$called, $places] = $this->direct(
			$file,
			$effects,
			$class,
			$receiversOf,
			$this->types->ofBody($file, $effects, $class),
			self::UnknownInBody,
			$read,
		);
		foreach ($effects->effects() as $effect) {
			if ($effect->getReason()->is(Reason::INCLUDE) || $effect->getReason()->is(Reason::EVAL)) {
				$places[] = [$file, self::Included];

				break;
			}
		}

		return [$called, $places];
	}

	/**
	 * @param Closure(Expr): list<ClassReflection> $receiversOf
	 * @param Closure(Expr): list<ClassReflection> $typesOf the classes an object may have, whose methods are not followed
	 * @param self::Unknown|self::UnknownInBody $unknown
	 * @param Closure(string): void $read
	 * @return array{Called, list<Place>}
	 */
	private function direct(
		string $file,
		VariableEffects $effects,
		?ClassReflection $class,
		Closure $receiversOf,
		Closure $typesOf,
		int $unknown,
		Closure $read
	): array
	{
		$called = [];
		$places = [];
		foreach ($effects->calls() as $site) {
			[$bodies, $direct] = $this->run(
				$file,
				$site->getNode(),
				$effects,
				$class,
				$receiversOf,
				$typesOf,
				$unknown,
				$read,
			);
			$called = [...$called, ...$bodies];
			$places = [...$places, ...$direct];
		}

		if ($this->conversions($effects, $class, $receiversOf, $typesOf, $read) !== []) {
			$places[] = [$file, self::Converted];
		}

		return [$called, $places];
	}

	/**
	 * @param Closure(Expr): list<ClassReflection> $receiversOf
	 * @param Closure(Expr): list<ClassReflection> $typesOf
	 * @param self::Unknown|self::UnknownInBody $unknown
	 * @param Closure(string): void $read
	 * @return array{Called, list<Place>}
	 */
	private function run(
		string $file,
		CallLike $call,
		VariableEffects $effects,
		?ClassReflection $class,
		Closure $receiversOf,
		Closure $typesOf,
		int $unknown,
		Closure $read
	): array
	{
		$called = [];
		foreach ($this->called->of($call, $effects, $class, $receiversOf, $read) as $body) {
			$called[] = [$file, $body];
		}

		$isSeen = $this->isCalleeSeen($call, $effects, $class, $receiversOf, $typesOf, $read)
			&& $this->areCallbacksSeen($call, $effects, $class, $receiversOf, $typesOf, $read);

		return [$called, $isSeen ? [] : [[$file, $unknown]]];
	}

	/**
	 * Whether the callee is one body that is followed, one of PHP, or not found.
	 *
	 * @param Closure(Expr): list<ClassReflection> $receiversOf
	 * @param Closure(Expr): list<ClassReflection> $typesOf
	 * @param Closure(string): void $read
	 */
	private function isCalleeSeen(
		CallLike $call,
		VariableEffects $effects,
		?ClassReflection $class,
		Closure $receiversOf,
		Closure $typesOf,
		Closure $read
	): bool
	{
		if ($call instanceof FuncCall && $call->name instanceof Expr) {
			if ($call->name instanceof Variable && ScriptTypes::isCallable($call->name, $effects)) {
				foreach (ScriptTypes::valuesOf($call->name, $effects) as $value) {
					if (!$this->isCallbackSeen($value, $effects, $class, $receiversOf, $typesOf, $read)) {
						return false;
					}
				}

				return true;
			}

			return CalledBodies::isLiteral($call->name)
				&& $this->isCallbackSeen($call->name, $effects, $class, $receiversOf, $typesOf, $read);
		}

		if ($call instanceof MethodCall || $call instanceof NullsafeMethodCall) {
			return $call->name instanceof Identifier && $this->isMethodSeen(
				$call->var,
				$call->name->name,
				$receiversOf,
				$typesOf,
				$read,
			);
		}

		if ($call instanceof New_ && $call->class instanceof Class_) {
			return $call->class->extends === null && $call->class->getMethod('__construct') === null;
		}

		if (
			($call instanceof New_ || $call instanceof StaticCall)
			&& (!$call->class instanceof Name || ($call instanceof StaticCall && !$call->name instanceof Identifier))
		) {
			return false;
		}

		$callees = $this->called->calleesOf($call, $effects, $class, $receiversOf, $read);
		foreach ($callees as $callee) {
			if (!$this->isBodySeen($callee, false)) {
				return false;
			}
		}

		if (!$call instanceof New_ && !$call instanceof StaticCall) {
			return true;
		}

		$name = strtolower($call->class->toString());
		if ($class === null && in_array($name, ['self', 'static', 'parent'], true)) {
			return false;
		}

		if ($call instanceof New_) {
			return $callees !== [] || $name !== 'static';
		}

		$receiver = $this->classNamed($call->class, $class);
		$method = $call->name instanceof Identifier ? $call->name->name : '';

		return $callees !== []
			? $name !== 'static' || $receiver === null || !$this->isOverridden($receiver, $method, $read)
			: $receiver === null
				|| !($receiver->hasNativeMethod('__callStatic') || $receiver->hasNativeMethod('__call'));
	}

	private function classNamed(Name $name, ?ClassReflection $class): ?ClassReflection
	{
		$lower = strtolower($name->toString());
		if ($lower === 'self' || $lower === 'static') {
			return $class;
		}

		if ($lower === 'parent') {
			return $class !== null ? $class->getParentClass() : null;
		}

		return $this->reflectionProvider->hasClass($name->toString())
			? $this->reflectionProvider->getClass($name->toString())
			: null;
	}

	/**
	 * @param Closure(Expr): list<ClassReflection> $receiversOf
	 * @param Closure(Expr): list<ClassReflection> $typesOf
	 * @param Closure(string): void $read
	 */
	private function isMethodSeen(
		Expr $object,
		string $method,
		Closure $receiversOf,
		Closure $typesOf,
		Closure $read
	): bool
	{
		$receivers = $receiversOf($object);
		$followed = $receivers !== [];
		$receivers = $followed ? $receivers : $typesOf($object);
		foreach ($receivers as $receiver) {
			self::readClass($receiver, $read);
			if (!$receiver->hasNativeMethod($method)) {
				if ($receiver->hasNativeMethod('__call')) {
					return false;
				}

				continue;
			}

			if (
				!$this->isBodySeen($receiver->getNativeMethod($method), !$followed)
				|| $this->isOverridden($receiver, $method, $read)
			) {
				return false;
			}
		}

		return $receivers !== [];
	}

	/**
	 * Whether the callee has a body that is followed or is one of PHP.
	 *
	 * @param FunctionReflection|ExtendedMethodReflection $callee
	 * @param bool $onlyOfPhp whether a body would not be followed
	 */
	private function isBodySeen($callee, bool $onlyOfPhp): bool
	{
		if ($callee instanceof FunctionReflection) {
			return $callee->isBuiltin() || $this->called->bodyOf($callee) !== null;
		}

		$class = $callee->getDeclaringClass();
		if ($class->getNativeReflection()->getMethod($callee->getName())->isAbstract()) {
			return false;
		}

		return $class->isBuiltin() || (!$onlyOfPhp && $this->called->bodyOf($callee) !== null);
	}

	/**
	 * Whether a subclass declares the method too, so another body may run.
	 *
	 * @param Closure(string): void $read
	 */
	private function isOverridden(ClassReflection $class, string $method, Closure $read): bool
	{
		$dependency = $class->isAnonymous() ? null : $this->finality->dependency($class, null);
		if ($dependency !== null) {
			$read(Dependencies::value(...$dependency));
		}

		return $this->finality->ofMethod($class, $method)->getReason() === FinalityAnswer::EXTENDED;
	}

	/**
	 * Whether each callback given is followed, or called by a body, which is asked itself.
	 *
	 * @param Closure(Expr): list<ClassReflection> $receiversOf
	 * @param Closure(Expr): list<ClassReflection> $typesOf
	 * @param Closure(string): void $read
	 */
	private function areCallbacksSeen(
		CallLike $call,
		VariableEffects $effects,
		?ClassReflection $class,
		Closure $receiversOf,
		Closure $typesOf,
		Closure $read
	): bool
	{
		$callees = $this->calleesOf($call, $effects, $class, $receiversOf, $typesOf, $read);
		$ofPhp = [];
		foreach ($callees as $callee) {
			$isOfPhp = $callee instanceof FunctionReflection
				? $callee->isBuiltin()
				: $callee->getDeclaringClass()->isBuiltin();
			if ($isOfPhp) {
				$ofPhp[] = $callee;
			}
		}

		foreach (array_values($call->getRawArgs()) as $position => $arg) {
			if (!$arg instanceof Arg) {
				continue;
			}

			if ($arg->unpack) {
				if (self::takeCallbackFrom($ofPhp, $position)) {
					return false;
				}

				continue;
			}

			$value = $arg->value;
			if ($value instanceof Expr\Closure || $value instanceof ArrowFunction || self::isNothing($value)) {
				continue;
			}

			$isLiteral = $value instanceof String_ || $value instanceof Array_;
			foreach (CalledBodies::parametersOf($isLiteral ? $callees : $ofPhp, $arg, $position) as $type) {
				$type = TypeCombinator::removeNull($type);
				if ($type->isCallable()->yes()) {
					if (!$this->isCallbackSeen($value, $effects, $class, $receiversOf, $typesOf, $read)) {
						return false;
					}
				} elseif ($type->isIterable()->yes() && $type->getIterableValueType()->isCallable()->yes()) {
					return false;
				}
			}
		}

		return true;
	}

	/**
	 * Whether the value is `null`, `true` or `false`.
	 */
	private static function isNothing(Expr $value): bool
	{
		return $value instanceof ConstFetch
			&& in_array(strtolower($value->name->toString()), ['null', 'true', 'false'], true);
	}

	/**
	 * The callees with those of the objects whose methods are not followed.
	 *
	 * @param Closure(Expr): list<ClassReflection> $receiversOf
	 * @param Closure(Expr): list<ClassReflection> $typesOf
	 * @param Closure(string): void $read
	 * @return list<FunctionReflection|ExtendedMethodReflection>
	 */
	private function calleesOf(
		CallLike $call,
		VariableEffects $effects,
		?ClassReflection $class,
		Closure $receiversOf,
		Closure $typesOf,
		Closure $read
	): array
	{
		if ($call instanceof FuncCall && $call->name instanceof Expr) {
			return [];
		}

		return $this->called->calleesOf(
			$call,
			$effects,
			$class,
			static function (Expr $object) use ($receiversOf, $typesOf): array {
				$receivers = $receiversOf($object);

				return $receivers !== [] ? $receivers : $typesOf($object);
			},
			$read,
		);
	}

	/**
	 * @param list<FunctionReflection|ExtendedMethodReflection> $callees
	 */
	private static function takeCallbackFrom(array $callees, int $position): bool
	{
		foreach ($callees as $callee) {
			foreach ($callee->getVariants() as $variant) {
				foreach ($variant->getParameters() as $i => $parameter) {
					if (
						($i >= $position || $parameter->isVariadic())
						&& TypeCombinator::removeNull($parameter->getType())->isCallable()->yes()
					) {
						return true;
					}
				}
			}
		}

		return false;
	}

	/**
	 * Whether the callback given or called there is one CalledBodies follows, or a name not found.
	 *
	 * @param Closure(Expr): list<ClassReflection> $receiversOf
	 * @param Closure(Expr): list<ClassReflection> $typesOf
	 * @param Closure(string): void $read
	 */
	private function isCallbackSeen(
		Expr $callback,
		VariableEffects $effects,
		?ClassReflection $class,
		Closure $receiversOf,
		Closure $typesOf,
		Closure $read
	): bool
	{
		if ($callback instanceof Expr\Closure || $callback instanceof ArrowFunction) {
			return true;
		}

		// `function(...)` is among the calls.
		if ($callback instanceof CallLike && $callback->isPartialFunctionApplication()) {
			return true;
		}

		$named = CalledBodies::callOf($callback);
		if ($named !== null) {
			return $this->isCalleeSeen($named, $effects, $class, $receiversOf, $typesOf, $read);
		}

		return $callback instanceof String_
			|| ($callback instanceof Array_
				&& (count($callback->items) !== 2 || $callback->items[1]->value instanceof String_));
	}

	/**
	 * @param Closure(Expr): list<ClassReflection> $receiversOf
	 * @param Closure(Expr): list<ClassReflection> $typesOf
	 * @param Closure(string): void $read
	 * @return list<Expr>
	 */
	private function conversions(
		VariableEffects $effects,
		?ClassReflection $class,
		Closure $receiversOf,
		Closure $typesOf,
		Closure $read
	): array
	{
		$objects = [];
		foreach (self::usedAsStrings($effects) as $value) {
			if ($this->isConverted($value, $typesOf, $read)) {
				$objects[] = $value;
			}
		}

		foreach ($effects->calls() as $site) {
			$call = $site->getNode();
			$given = [];
			foreach (array_values($call->getRawArgs()) as $position => $arg) {
				if ($arg instanceof Arg && !$arg->unpack && $this->isConverted($arg->value, $typesOf, $read)) {
					$given[$position] = $arg;
				}
			}

			if ($given === []) {
				continue;
			}

			$callees = $this->calleesOf($call, $effects, $class, $receiversOf, $typesOf, $read);
			foreach ($given as $position => $arg) {
				foreach (CalledBodies::parametersOf($callees, $arg, $position) as $type) {
					if ($this->takesString($type, $typesOf($arg->value))) {
						$objects[] = $arg->value;

						break;
					}
				}
			}
		}

		return $objects;
	}

	/**
	 * The expressions whose value the body uses as a string.
	 *
	 * @return list<Expr>
	 */
	private static function usedAsStrings(VariableEffects $effects): array
	{
		$values = [];
		$use = static function (Node $node) use (&$values): bool {
			if ($node instanceof Echo_) {
				$values = [...$values, ...array_values($node->exprs)];
			} elseif ($node instanceof Expr\Print_ || $node instanceof Expr\Cast\String_) {
				$values[] = $node->expr;
			} elseif ($node instanceof Expr\BinaryOp\Concat) {
				$values = [...$values, $node->left, $node->right];
			} elseif ($node instanceof Expr\AssignOp\Concat) {
				$values = [...$values, $node->var, $node->expr];
			} elseif ($node instanceof InterpolatedString) {
				foreach ($node->parts as $part) {
					if ($part instanceof Expr) {
						$values[] = $part;
					}
				}
			}

			return false;
		};
			BodyNodes::find($effects->getNode()->getStmts() ?? [], $use, true);

			return $values;
	}

	/**
	 * Whether the value is an object of a known class whose method, not one of PHP, makes its string.
	 *
	 * @param Closure(Expr): list<ClassReflection> $typesOf
	 * @param Closure(string): void $read
	 */
	private function isConverted(Expr $value, Closure $typesOf, Closure $read): bool
	{
		if ($value instanceof Node\Scalar || $value instanceof Expr\BinaryOp || $value instanceof Array_) {
			return false;
		}

		foreach ($typesOf($value) as $class) {
			self::readClass($class, $read);
			$isSeen = $class->hasNativeMethod('__toString')
				? $this->isBodySeen($class->getNativeMethod('__toString'), true)
				: !$class->isInterface();
			if (!$isSeen || $this->isOverridden($class, '__toString', $read)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the parameter gets the string of the object.
	 *
	 * @param list<ClassReflection> $classes
	 */
	private function takesString(Type $type, array $classes): bool
	{
		if ($type instanceof MixedType || TypeCombinator::intersect($type, new StringType()) instanceof NeverType) {
			return false;
		}

		// A type of unrelated classes with a string but not of any object stands for all of them, taken for their string.
		if (
			$type->isSuperTypeOf(new ObjectType(Throwable::class))->yes()
			&& $type->isSuperTypeOf(new ObjectType(ReflectionClass::class))->yes()
			&& !$type->isSuperTypeOf(new ObjectType(stdClass::class))->yes()
		) {
			return true;
		}

		foreach ($classes as $class) {
			if ($type->isSuperTypeOf(new ObjectType($class->getName()))->no()) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param Closure(string): void $read
	 */
	private static function readClass(ClassReflection $class, Closure $read): void
	{
		foreach ([$class, ...array_values($class->getAncestors())] as $declaring) {
			$file = $declaring->getFileName();
			if ($file !== null) {
				$read($file);
			}
		}
	}

}
