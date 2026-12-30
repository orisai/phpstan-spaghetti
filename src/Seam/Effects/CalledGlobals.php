<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Seam\Effects;

use Closure;
use OriPhpstan\Trace\Dispatch\ArgumentPassing;
use OriPhpstan\Trace\Facts\VariableEffect;
use OriPhpstan\Trace\Facts\VariableEffects;
use OriPhpstan\Trace\Summary\MethodSummaries;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use PHPStan\Php\PhpVersion;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\FunctionReflection;
use PHPStan\Reflection\ReflectionProvider;
use SplObjectStorage;
use function in_array;

/**
 * Whether a call may define a global variable: the body it runs, or one that calls, binds it (`global $x`) or writes
 * it (`$GLOBALS['x'] = …`). What the body does with it is not followed.
 */
final class CalledGlobals
{

	/** How many bodies deep the calls are followed. */
	public const Depth = ReferenceArguments::Depth;

	private const Reads = [VariableEffect::READ, VariableEffect::GUARDED_READ, VariableEffect::UNSET];

	private ArgumentPassing $passing;

	private MethodSummaries $summaries;

	private int $phpVersionId;

	public function __construct(
		ReflectionProvider $reflectionProvider,
		MethodSummaries $summaries,
		PhpVersion $phpVersion
	)
	{
		$this->passing = new ArgumentPassing($reflectionProvider);
		$this->summaries = $summaries;
		$this->phpVersionId = $phpVersion->getVersionId();
	}

	/**
	 * @param VariableEffects $effects the facts of the top level making the call
	 * @param list<ClassReflection> $receivers the classes the object a method is called on may have
	 * @param Closure(string): void $read told the file of each declaration and body read
	 */
	public function mayDefine(
		CallLike $call,
		string $name,
		VariableEffects $effects,
		array $receivers,
		Closure $read
	): bool
	{
		/** @var SplObjectStorage<Node\FunctionLike, int> $seen */
		$seen = new SplObjectStorage();
		foreach ($receivers !== [] ? $receivers : [null] as $receiver) {
			if ($this->callDefines(
				$call,
				$name,
				$effects,
				null,
				static fn (Expr $object): ?ClassReflection => $receiver,
				$read,
				0,
				$seen,
			)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a call the file's top level makes may define the variable.
	 *
	 * @param Closure(string): void $read
	 */
	public function mayFileDefine(string $file, string $name, Closure $read): bool
	{
		$read($file);
		$script = $this->summaries->scriptNode($file);
		/** @var SplObjectStorage<Node\FunctionLike, int> $seen */
		$seen = new SplObjectStorage();

		return $script !== null && $this->callsDefine(
			VariableEffects::of($script, $this->phpVersionId),
			$name,
			null,
			$read,
			0,
			$seen,
		);
	}

	/**
	 * @param Closure(string): void $read
	 * @param SplObjectStorage<Node\FunctionLike, int> $seen the bodies followed, each with the depth it was followed at
	 */
	private function callsDefine(
		VariableEffects $effects,
		string $name,
		?ClassReflection $lexicalClass,
		Closure $read,
		int $depth,
		SplObjectStorage $seen
	): bool
	{
		$receiverOf = static fn (Expr $object): ?ClassReflection => $object instanceof Variable && $object->name === 'this'
			? $lexicalClass
			: null;
		foreach ($effects->calls() as $site) {
			if ($this->callDefines(
				$site->getNode(),
				$name,
				$effects,
				$lexicalClass,
				$receiverOf,
				$read,
				$depth,
				$seen,
			)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param Closure(Expr): (ClassReflection|null) $receiverOf
	 * @param Closure(string): void $read
	 * @param SplObjectStorage<Node\FunctionLike, int> $seen
	 */
	private function callDefines(
		CallLike $call,
		string $name,
		VariableEffects $effects,
		?ClassReflection $lexicalClass,
		Closure $receiverOf,
		Closure $read,
		int $depth,
		SplObjectStorage $seen
	): bool
	{
		if ($depth >= self::Depth) {
			return false;
		}

		$body = $this->bodyOf($call, $effects, $lexicalClass, $receiverOf, $read);
		if ($body === null) {
			return false;
		}

		[$node, $class] = $body;
		if ($seen->contains($node) && $seen[$node] <= $depth) {
			return false;
		}

		$seen[$node] = $depth;
		$inner = VariableEffects::of($node, $this->phpVersionId);
		foreach ($inner->globals() as $effect) {
			if (
				($effect->getName() === null || $effect->getName() === $name)
				&& !in_array($effect->getKind(), self::Reads, true)
			) {
				return true;
			}
		}

		return $this->callsDefine($inner, $name, $class, $read, $depth + 1, $seen);
	}

	/**
	 * @param Closure(Expr): (ClassReflection|null) $receiverOf
	 * @param Closure(string): void $read
	 * @return array{Function_|ClassMethod|Expr\Closure, ClassReflection|null}|null the body and the class of its code
	 */
	private function bodyOf(
		CallLike $call,
		VariableEffects $effects,
		?ClassReflection $lexicalClass,
		Closure $receiverOf,
		Closure $read
	): ?array
	{
		if ($call instanceof FuncCall && $call->name instanceof Expr\Closure) {
			return [$call->name, $lexicalClass];
		}

		$callee = $this->passing->callee($call, $effects, $lexicalClass, $receiverOf, $read);
		$body = $callee !== null && $callee !== false ? $this->summaries->bodyOf($callee) : null;
		if ($callee === null || $callee === false || $body === null) {
			return null;
		}

		$read($body[0]);

		return [$body[1], $callee instanceof FunctionReflection ? null : $callee->getDeclaringClass()];
	}

}
