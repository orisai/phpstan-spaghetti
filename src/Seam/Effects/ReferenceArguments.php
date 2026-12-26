<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Seam\Effects;

use Closure;
use OriPhpstan\Trace\Dispatch\ArgumentPassing;
use OriPhpstan\Trace\Facts\Assumptions;
use OriPhpstan\Trace\Facts\ReachingWrites;
use OriPhpstan\Trace\Facts\Reason;
use OriPhpstan\Trace\Facts\Tier;
use OriPhpstan\Trace\Facts\VariableEffect;
use OriPhpstan\Trace\Facts\VariableEffects;
use OriPhpstan\Trace\Summary\MethodSummaries;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\ExtendedMethodReflection;
use PHPStan\Reflection\FunctionReflection;
use PHPStan\Reflection\ReflectionProvider;
use SplObjectStorage;
use function array_keys;
use function count;
use function in_array;
use function max;

/**
 * What a call does with a variable passed to it, by its callee's declaration and, for a parameter taken by reference,
 * by the callee's body: whether it may read the value the variable enters with, how surely it replaces it.
 */
final class ReferenceArguments
{

	/** How many callee bodies one answer follows a by-reference parameter through. */
	public const Depth = 4;

	private ArgumentPassing $passing;

	private MethodSummaries $summaries;

	private ?int $phpVersionId;

	/** @var SplObjectStorage<Function_|ClassMethod, VariableEffects> */
	private SplObjectStorage $effects;

	/** @var SplObjectStorage<Function_|ClassMethod, array<string, array{bool, int, list<string>}>> by parameter and depth */
	private SplObjectStorage $answers;

	/** @var SplObjectStorage<Function_|ClassMethod, array<int, array{array<string, true>, list<string>}>> by depth, the names and the files read */
	private SplObjectStorage $names;

	/** @var SplObjectStorage<VariableEffects, SplObjectStorage<Variable, array{CallLike, int}>> */
	private SplObjectStorage $arguments;

	/**
	 * @param int|null $phpVersionId the analysed PHP version (`PHP_VERSION_ID` format)
	 */
	public function __construct(ReflectionProvider $reflectionProvider, MethodSummaries $summaries, ?int $phpVersionId)
	{
		$this->passing = new ArgumentPassing($reflectionProvider);
		$this->summaries = $summaries;
		$this->phpVersionId = $phpVersionId;
		$this->effects = new SplObjectStorage();
		$this->answers = new SplObjectStorage();
		$this->names = new SplObjectStorage();
		$this->arguments = new SplObjectStorage();
	}

	/**
	 * Whether the call may read the value of the variable it takes as a whole argument at the position.
	 *
	 * @param VariableEffects $effects the facts of the body making the call
	 * @param ClassReflection|null $lexicalClass the class whose code the body is, null for a function or a top level
	 * @param Closure(string): void $read told the file of each declaration and body read
	 */
	public function reads(
		CallLike $call,
		int $position,
		VariableEffects $effects,
		?ClassReflection $lexicalClass,
		Closure $read
	): bool
	{
		$cut = false;

		return $this->answer($call, $position, $effects, $lexicalClass, $read, [], $cut)[0];
	}

	/**
	 * How surely the call replaces the variable it may write.
	 *
	 * @param ClassReflection|null $lexicalClass as for reads()
	 * @param Closure(string): void $read
	 */
	public function writes(
		CallLike $call,
		string $name,
		VariableEffects $effects,
		?ClassReflection $lexicalClass,
		Closure $read
	): int
	{
		$cut = false;

		return $this->callWrites($call, $name, $effects, $lexicalClass, $read, [], $cut);
	}

	/**
	 * Whether the call may read the value a global variable has where it is made, and how surely it replaces it: by the
	 * known callee's own `global` and `$GLOBALS` effects and the calls it makes; a callee not known does neither.
	 *
	 * @param VariableEffects $effects the facts of the body making the call
	 * @param ClassReflection|null $lexicalClass as for reads()
	 * @param Closure(string): void $read
	 * @return array{bool, int}
	 */
	public function global(
		CallLike $call,
		string $name,
		VariableEffects $effects,
		?ClassReflection $lexicalClass,
		Closure $read
	): array
	{
		$cut = false;

		return $this->globalAnswer($call, $name, $effects, $lexicalClass, $read, [], $cut);
	}

	/**
	 * The globals the bodies the call runs name, as far as global() follows them: for any other name it answers the same.
	 *
	 * @param VariableEffects $effects the facts of the body making the call
	 * @param ClassReflection|null $lexicalClass as for reads()
	 * @param Closure(string): void $read
	 * @return array<string, true>
	 */
	public function globalNames(
		CallLike $call,
		VariableEffects $effects,
		?ClassReflection $lexicalClass,
		Closure $read,
		int $depth = 0
	): array
	{
		$callee = $depth < self::Depth ? $this->calleeBody($call, $effects, $lexicalClass, $read) : null;
		if ($callee === null) {
			return [];
		}

		[$file, $node, $declaringClass] = $callee;
		$read($file);
		$known = $this->names->contains($node) ? $this->names[$node][$depth] ?? null : null;
		if ($known === null) {
			$files = [];
			$collect = static function (string $file) use (&$files): void {
				$files[$file] = true;
			};
			$names = [];
			$inner = $this->effectsOf($node);
			foreach ($inner->globals() as $effect) {
				if ($effect->getName() !== null) {
					$names[$effect->getName()] = true;
				}
			}

			foreach ($inner->calls() as $site) {
				$names += $this->globalNames($site->getNode(), $inner, $declaringClass, $collect, $depth + 1);
			}

			$known = [$names, array_keys($files)];
			$this->names[$node] = ($this->names->contains($node) ? $this->names[$node] : []) + [$depth => $known];
		}

		foreach ($known[1] as $dependency) {
			$read($dependency);
		}

		return $known[0];
	}

	/**
	 * Whether an effect reads the value its variable has: a read, an update, a write through it, a closure capturing
	 * it, a whole argument as the call reads it (reads()).
	 *
	 * @param VariableEffects $effects the facts of the body the effect is of
	 * @param ClassReflection|null $lexicalClass as for reads()
	 * @param Closure(string): void $read
	 */
	public function isRead(
		VariableEffect $effect,
		VariableEffects $effects,
		?ClassReflection $lexicalClass,
		Closure $read
	): bool
	{
		$cut = false;

		return self::readKind($effect) && $this->readEffect($effect, $effects, $lexicalClass, $read, [], $cut);
	}

	/**
	 * @param Closure(string): void $read
	 * @param list<string> $stack
	 */
	private function readEffect(
		VariableEffect $effect,
		VariableEffects $effects,
		?ClassReflection $lexicalClass,
		Closure $read,
		array $stack,
		bool &$cut
	): bool
	{
		$argument = $this->argumentOf($effects, $effect->getVariable());

		return $argument === null
			|| $this->answer($argument[0], $argument[1], $effects, $lexicalClass, $read, $stack, $cut)[0];
	}

	private static function readKind(VariableEffect $effect): bool
	{
		$kind = $effect->getKind();

		return $kind === VariableEffect::READ
			|| $kind === VariableEffect::GUARDED_READ
			|| $kind === VariableEffect::EXPOSED
			|| $kind === VariableEffect::UPDATE
			|| $kind === VariableEffect::WRITE_THROUGH;
	}

	/**
	 * The call and position a variable is passed at as a whole argument.
	 *
	 * @return array{CallLike, int}|null
	 */
	private function argumentOf(VariableEffects $effects, ?Variable $variable): ?array
	{
		if (!$this->arguments->contains($effects)) {
			$arguments = new SplObjectStorage();
			foreach ($effects->calls() as $site) {
				$position = 0;
				foreach ($site->getNode()->getRawArgs() as $arg) {
					if (!$arg instanceof Arg) {
						continue;
					}

					if ($arg->value instanceof Variable) {
						$arguments[$arg->value] = [$site->getNode(), $position];
					}

					$position++;
				}
			}

			$this->arguments[$effects] = $arguments;
		}

		$arguments = $this->arguments[$effects];

		return $variable !== null && $arguments->contains($variable) ? $arguments[$variable] : null;
	}

	/**
	 * @param Closure(string): void $read
	 * @param list<string> $stack the parameters being followed, as `<file>:<line>:<name>`
	 * @param bool $cut set where an answer met a parameter being followed
	 */
	private function callWrites(
		CallLike $call,
		string $name,
		VariableEffects $effects,
		?ClassReflection $lexicalClass,
		Closure $read,
		array $stack,
		bool &$cut
	): int
	{
		$tier = null;
		$position = 0;
		foreach ($call->getRawArgs() as $arg) {
			if (!$arg instanceof Arg) {
				continue;
			}

			if ($arg->value instanceof Variable && $arg->value->name === $name) {
				$written = $this->answer($call, $position, $effects, $lexicalClass, $read, $stack, $cut)[1];
				$tier = $tier === null ? $written : max($tier, $written);
			}

			$position++;
		}

		return $tier ?? Tier::CERTAIN;
	}

	/**
	 * @param Closure(string): void $read
	 * @param list<string> $stack
	 * @return array{bool, int} whether the call may read the argument's value, how surely it replaces it
	 */
	private function answer(
		CallLike $call,
		int $position,
		VariableEffects $effects,
		?ClassReflection $lexicalClass,
		Closure $read,
		array $stack,
		bool &$cut
	): array
	{
		$receiverOf = static fn (Expr $receiver): ?ClassReflection => $receiver instanceof Variable
			&& $receiver->name === 'this'
				? $lexicalClass
				: null;
		$declared = $this->passing->declared($call, $position, $effects, $lexicalClass, $receiverOf, $read);
		if ($declared !== true) {
			return [true, $declared === false ? Tier::NEVER : Tier::CERTAIN];
		}

		$parameter = $this->passing->parameter($call, $position, $effects, $lexicalClass, $receiverOf, $read);
		if ($parameter === null) {
			return [false, Tier::CERTAIN];
		}

		$body = self::overridable($call, $parameter[0], $lexicalClass) ? null : $this->summaries->bodyOf($parameter[0]);
		if ($body === null) {
			return self::declaredReading(
				$parameter[0],
				$parameter[1],
			) ? [true, Tier::POSSIBLE] : [false, Tier::CERTAIN];
		}

		[$declaration, $name] = $parameter;
		[$file, $node] = $body;
		$read($file);
		$key = $file . ':' . $node->getStartLine() . ':' . $name;
		if (in_array($key, $stack, true)) {
			$cut = true;

			return [false, Tier::CERTAIN];
		}

		if (count($stack) >= self::Depth) {
			return [false, Tier::CERTAIN];
		}

		$memo = $name . '@' . count($stack);
		$known = $this->answers->contains($node) ? $this->answers[$node][$memo] ?? null : null;
		if ($known !== null) {
			foreach ($known[2] as $dependency) {
				$read($dependency);
			}

			return [$known[0], $known[1]];
		}

		$files = [];
		$collect = static function (string $file) use (&$files, $read): void {
			$files[$file] = true;
			$read($file);
		};
		$inner = false;
		[$reads, $writes] = $this->parameter(
			$node,
			$name,
			$declaration instanceof FunctionReflection ? null : $declaration->getDeclaringClass(),
			$collect,
			[...$stack, $key],
			$inner,
		);
		if ($inner) {
			$cut = true;
		} else {
			$answers = $this->answers->contains($node) ? $this->answers[$node] : [];
			$answers[$memo] = [$reads, $writes, array_keys($files)];
			$this->answers[$node] = $answers;
		}

		return [$reads, $writes];
	}

	/**
	 * @param Closure(string): void $read
	 * @param list<string> $stack
	 * @return array{bool, int}
	 */
	private function globalAnswer(
		CallLike $call,
		string $name,
		VariableEffects $effects,
		?ClassReflection $lexicalClass,
		Closure $read,
		array $stack,
		bool &$cut
	): array
	{
		$callee = $this->calleeBody($call, $effects, $lexicalClass, $read);
		if ($callee === null) {
			return [false, Tier::NEVER];
		}

		[$file, $node, $declaringClass] = $callee;
		$read($file);
		$key = $file . ':' . $node->getStartLine() . ':$' . $name;
		if (in_array($key, $stack, true)) {
			$cut = true;

			return [false, Tier::CERTAIN];
		}

		if (count($stack) >= self::Depth) {
			return [false, Tier::CERTAIN];
		}

		$memo = '$' . $name . '@' . count($stack);
		$known = $this->answers->contains($node) ? $this->answers[$node][$memo] ?? null : null;
		if ($known !== null) {
			foreach ($known[2] as $dependency) {
				$read($dependency);
			}

			return [$known[0], $known[1]];
		}

		$files = [];
		$collect = static function (string $file) use (&$files, $read): void {
			$files[$file] = true;
			$read($file);
		};
		$inner = false;
		[$reads, $writes] = $this->globalIn(
			$node,
			$name,
			$declaringClass,
			$collect,
			[...$stack, $key],
			$inner,
		);
		if ($inner) {
			$cut = true;
		} else {
			$answers = $this->answers->contains($node) ? $this->answers[$node] : [];
			$answers[$memo] = [$reads, $writes, array_keys($files)];
			$this->answers[$node] = $answers;
		}

		return [$reads, $writes];
	}

	/**
	 * The file, the body and the class of the known callee a call surely runs.
	 *
	 * @param Closure(string): void $read
	 * @return array{string, Function_|ClassMethod, ClassReflection|null}|null
	 */
	private function calleeBody(
		CallLike $call,
		VariableEffects $effects,
		?ClassReflection $lexicalClass,
		Closure $read
	): ?array
	{
		$receiverOf = static fn (Expr $receiver): ?ClassReflection => $receiver instanceof Variable
			&& $receiver->name === 'this'
				? $lexicalClass
				: null;
		$callee = $this->passing->callee($call, $effects, $lexicalClass, $receiverOf, $read);
		if ($callee === null || $callee === false || self::overridable($call, $callee, $lexicalClass)) {
			return null;
		}

		$body = $this->summaries->bodyOf($callee);

		return $body !== null
			? [$body[0], $body[1], $callee instanceof FunctionReflection ? null : $callee->getDeclaringClass()]
			: null;
	}

	/**
	 * Whether the body may read the value the global has when the body is entered, and how surely it replaces it; a body
	 * reaching globals the trace cannot name replaces it and reads nothing.
	 *
	 * @param Function_|ClassMethod $node
	 * @param Closure(string): void $read
	 * @param list<string> $stack
	 * @return array{bool, int}
	 */
	private function globalIn(
		$node,
		string $name,
		?ClassReflection $lexicalClass,
		Closure $read,
		array $stack,
		bool &$cut
	): array
	{
		$effects = $this->effectsOf($node);
		$flow = $effects->flow();
		if ($flow->isOpen()) {
			return [false, Tier::CERTAIN];
		}

		$bound = false;
		$readsGlobals = false;
		$writesGlobals = false;
		foreach ($effects->globals() as $effect) {
			if ($effect->getName() === null) {
				return [false, Tier::CERTAIN];
			}

			if ($effect->getName() !== $name) {
				continue;
			}

			$kind = $effect->getKind();
			if ($kind === VariableEffect::BIND) {
				$bound = true;
			} elseif (self::readKind($effect)) {
				$readsGlobals = true;
				$writesGlobals = $writesGlobals || $kind === VariableEffect::UPDATE;
			} else {
				$writesGlobals = true;
			}
		}

		$entries = [];
		foreach ($bound ? $effects->effectsOn($name) : [] as $effect) {
			$kind = $effect->getKind();
			$reason = $effect->getReason();
			if ($effect->getName() !== null && $kind === VariableEffect::EXPOSED && $reason->is(Reason::GLOBAL)) {
				$entries[] = $effect;
			} elseif (
				$effect->getName() === null
				|| $kind === VariableEffect::BIND
				|| $kind === VariableEffect::UNSET
				|| (
					$kind === VariableEffect::EXPOSED
					&& ($reason->is(Reason::STATIC) || $reason->is(Reason::CLOSURE_USE, Reason::BY_REFERENCE))
				)
			) {
				return [false, Tier::CERTAIN];
			}
		}

		$assumptions = Assumptions::none();
		$nestedReads = false;
		$nestedWrites = Tier::NEVER;
		foreach ($effects->calls() as $site) {
			$call = $site->getNode();
			[$reads, $writes] = $this->globalAnswer($call, $name, $effects, $lexicalClass, $read, $stack, $cut);
			$nestedWrites = max($nestedWrites, $writes);
			$nestedReads = $nestedReads || $reads;

			$byReference = null;
			foreach ($bound ? $effects->effectsOn($name) : [] as $effect) {
				if (
					$effect->getKind() === VariableEffect::MAY_WRITE
					&& $effect->getPoint()->getNode() === $call
					&& $effect->getName() !== null
				) {
					$byReference = $this->callWrites($call, $name, $effects, $lexicalClass, $read, $stack, $cut);
				}
			}

			if ($bound && ($byReference !== null || $writes !== Tier::NEVER)) {
				$assumptions = $assumptions->with($call, $name, max($byReference ?? Tier::NEVER, $writes));
			}
		}

		$localWrites = false;
		$readsEntry = false;
		foreach ($bound ? $effects->effectsOn($name) : [] as $effect) {
			if (in_array($effect, $entries, true)) {
				continue;
			}

			if (self::readKind($effect)) {
				$readsEntry = $readsEntry || (
					self::holdsAny($flow->reachingWrites($effect->getPoint(), $name, $assumptions), $entries)
					&& $this->readEffect($effect, $effects, $lexicalClass, $read, $stack, $cut)
				);
			}

			$localWrites = $localWrites || !self::readKind($effect) || $effect->getKind() === VariableEffect::UPDATE;
		}

		$writes = $nestedWrites;
		if ($writesGlobals) {
			$writes = Tier::CERTAIN;
		} elseif ($bound) {
			$exit = $flow->reachingWritesAtExit($name, $assumptions);
			$writes = max($writes, self::holdsAny($exit, $entries) ? self::others($exit, $entries) : Tier::CERTAIN);
		}

		if ($writesGlobals || $nestedWrites !== Tier::NEVER) {
			return [false, $writes];
		}

		return [$readsEntry || (($readsGlobals || $nestedReads) && !$localWrites), $writes];
	}

	/**
	 * Whether the body may read the value the parameter enters with, and how surely it replaces it before it returns.
	 *
	 * @param Function_|ClassMethod $node
	 * @param Closure(string): void $read
	 * @param list<string> $stack
	 * @return array{bool, int}
	 */
	private function parameter(
		$node,
		string $name,
		?ClassReflection $lexicalClass,
		Closure $read,
		array $stack,
		bool &$cut
	): array
	{
		$effects = $this->effectsOf($node);
		$flow = $effects->flow();
		$variable = null;
		foreach ($node->params as $param) {
			if ($param->var instanceof Variable && $param->var->name === $name) {
				$variable = $param->var;
			}
		}

		$entry = null;
		foreach ($effects->effectsOn($name) as $effect) {
			if ($effect->getKind() === VariableEffect::BIND && $effect->getVariable() === $variable) {
				$entry = $effect;
			}
		}

		if ($flow->isOpen() || $entry === null || self::opaque($effects, $name, $entry)) {
			return [false, Tier::CERTAIN];
		}

		$assumptions = Assumptions::none();
		$reads = [];
		foreach ($effects->effectsOn($name) as $effect) {
			$operation = $effect->getPoint()->getNode();
			if (self::readKind($effect)) {
				$reads[] = $effect;
			} elseif ($effect->getKind() === VariableEffect::MAY_WRITE && $operation instanceof CallLike) {
				$assumptions = $assumptions->with(
					$operation,
					$name,
					$effect->getName() === null
						? Tier::CERTAIN
						: $this->callWrites($operation, $name, $effects, $lexicalClass, $read, $stack, $cut),
				);
			}
		}

		$readsEntry = false;
		foreach ($reads as $effect) {
			if (
				self::holds($flow->reachingWrites($effect->getPoint(), $name, $assumptions), $entry)
				&& $this->readEffect($effect, $effects, $lexicalClass, $read, $stack, $cut)
			) {
				$readsEntry = true;
			}
		}

		return [
			$readsEntry,
			self::holds($flow->reachingWritesAtExit($name, $assumptions), $entry) ? Tier::POSSIBLE : Tier::CERTAIN,
		];
	}

	/**
	 * Whether the body may reach the parameter in a way its effects do not name: a variable variable, a function reading
	 * the scope by name, another reference to it.
	 */
	private static function opaque(VariableEffects $effects, string $name, VariableEffect $entry): bool
	{
		foreach ($effects->effectsOn($name) as $effect) {
			$reason = $effect->getReason();
			if (
				$effect->getName() === null
				|| ($effect->getKind() === VariableEffect::BIND && $effect !== $entry)
				|| (
					$effect->getKind() === VariableEffect::EXPOSED
					&& (
						$reason->is(Reason::GLOBAL)
						|| $reason->is(Reason::STATIC)
						|| $reason->is(Reason::CLOSURE_USE, Reason::BY_REFERENCE)
					)
				)
			) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a method call may run an override of the declaration instead of its body.
	 *
	 * @param FunctionReflection|ExtendedMethodReflection $declaration
	 */
	private static function overridable(CallLike $call, $declaration, ?ClassReflection $lexicalClass): bool
	{
		if ($declaration instanceof FunctionReflection || $declaration->isPrivate() || $declaration->isFinal()->yes()) {
			return false;
		}

		$virtual = $call instanceof MethodCall
			|| $call instanceof NullsafeMethodCall
			|| ($call instanceof StaticCall && $call->class instanceof Name && $call->class->toLowerString() === 'static');

		return $virtual && ($lexicalClass === null || !$lexicalClass->isFinal());
	}

	/**
	 * Whether an internal declaration reads the value of the variable its parameter takes by reference, as PHPStan's
	 * signatures tell it; a declaration of code is never known to.
	 *
	 * @param FunctionReflection|ExtendedMethodReflection $declaration
	 */
	private static function declaredReading($declaration, string $name): bool
	{
		$internal = $declaration instanceof FunctionReflection
			? $declaration->isBuiltin()
			: $declaration->getDeclaringClass()->isBuiltin();
		if (!$internal) {
			return false;
		}

		foreach ($declaration->getVariants() as $variant) {
			foreach ($variant->getParameters() as $parameter) {
				if ($parameter->getName() === $name && !$parameter->passedByReference()->createsNewVariable()) {
					return true;
				}
			}
		}

		return false;
	}

	private static function holds(ReachingWrites $writes, VariableEffect $entry): bool
	{
		return in_array($entry, $writes->getEffects(), true);
	}

	/**
	 * @param list<VariableEffect> $entries
	 */
	private static function holdsAny(ReachingWrites $writes, array $entries): bool
	{
		foreach ($entries as $entry) {
			if (self::holds($writes, $entry)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * How surely a write other than the entries is among the writes: possibly, or never; the variable is partial only
	 * as a reference to the global, whose changes by the calls the body makes are answered on their own.
	 *
	 * @param list<VariableEffect> $entries
	 */
	private static function others(ReachingWrites $writes, array $entries): int
	{
		foreach ($writes->getWrites() as $write) {
			if (!in_array($write->getEffect(), $entries, true)) {
				return Tier::POSSIBLE;
			}
		}

		return Tier::NEVER;
	}

	/**
	 * @param Function_|ClassMethod $node
	 */
	private function effectsOf($node): VariableEffects
	{
		$effects = $this->effects->contains($node) ? $this->effects[$node] : null;
		if ($effects === null) {
			$effects = VariableEffects::of($node, $this->phpVersionId);
			$this->effects[$node] = $effects;
		}

		return $effects;
	}

}
