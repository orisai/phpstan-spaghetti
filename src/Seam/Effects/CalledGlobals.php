<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Seam\Effects;

use Closure;
use OriPhpstan\Trace\Dispatch\ArgumentPassing;
use OriPhpstan\Trace\Facts\VariableEffect;
use OriPhpstan\Trace\Facts\VariableEffects;
use OriPhpstan\Trace\Summary\MethodSummaries;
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
use function array_keys;
use function implode;
use function in_array;

/**
 * The global variables a call may define (`global $x`, `$GLOBALS['x'] = …` in a body it runs), each with the
 * expressions the body may leave it with, null for a value not seen.
 *
 * @phpstan-type Names array<string, list<Expr|null>>
 */
final class CalledGlobals
{

	/** How many bodies deep the calls are followed. */
	public const Depth = ReferenceArguments::Depth;

	/** Stands among the names for a variable the body does not name: any. */
	private const Any = '';

	private const Reads = [VariableEffect::READ, VariableEffect::GUARDED_READ, VariableEffect::UNSET];

	private ArgumentPassing $passing;

	private MethodSummaries $summaries;

	private int $phpVersionId;

	/** @var array<string, array{Names, list<string>}> by body, class and depth: the names, the files read */
	private array $bodies = [];

	/** @var array<string, array{Names, list<string>}> by file */
	private array $files = [];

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
	 * @param Names $names
	 */
	public static function has(array $names, string $name): bool
	{
		return isset($names[$name]) || isset($names[self::Any]);
	}

	/**
	 * @param VariableEffects $effects the facts of the top level making the call
	 * @param list<ClassReflection> $receivers the classes the object a method is called on may have
	 * @param Closure(string): void $read told the file of each declaration and body read
	 * @return Names
	 */
	public function ofCall(CallLike $call, VariableEffects $effects, array $receivers, Closure $read): array
	{
		$names = [];
		foreach ($receivers !== [] ? $receivers : [null] as $receiver) {
			$names = self::merged($names, $this->namesOf(
				$call,
				$effects,
				null,
				static fn (Expr $object): ?ClassReflection => $receiver,
				$read,
				0,
			));
		}

		return $names;
	}

	/**
	 * The same for every call the file's top level makes.
	 *
	 * @param Closure(string): void $read
	 * @return Names
	 */
	public function ofFile(string $file, Closure $read): array
	{
		if (!isset($this->files[$file])) {
			$files = [$file => true];
			$script = $this->summaries->scriptNode($file);
			$names = $script !== null
				? $this->ofCalls(
					VariableEffects::of($script, $this->phpVersionId),
					null,
					static function (string $file) use (&$files): void {
						$files[$file] = true;
					},
					0,
				)
				: [];
			$this->files[$file] = [$names, array_keys($files)];
		}

		return self::known($this->files[$file], $read);
	}

	/**
	 * @param array{Names, list<string>} $answer
	 * @param Closure(string): void $read
	 * @return Names
	 */
	private static function known(array $answer, Closure $read): array
	{
		foreach ($answer[1] as $file) {
			$read($file);
		}

		return $answer[0];
	}

	/**
	 * @param Closure(string): void $read
	 * @return Names
	 */
	private function ofCalls(VariableEffects $effects, ?ClassReflection $lexicalClass, Closure $read, int $depth): array
	{
		$receiverOf = static fn (Expr $object): ?ClassReflection => $object instanceof Variable && $object->name === 'this'
			? $lexicalClass
			: null;
		$names = [];
		foreach ($effects->calls() as $site) {
			$names = self::merged(
				$names,
				$this->namesOf($site->getNode(), $effects, $lexicalClass, $receiverOf, $read, $depth),
			);
		}

		return $names;
	}

	/**
	 * @param Closure(Expr): (ClassReflection|null) $receiverOf
	 * @param Closure(string): void $read
	 * @return Names
	 */
	private function namesOf(
		CallLike $call,
		VariableEffects $effects,
		?ClassReflection $lexicalClass,
		Closure $receiverOf,
		Closure $read,
		int $depth
	): array
	{
		$body = $depth < self::Depth ? $this->bodyOf($call, $effects, $lexicalClass, $receiverOf, $read) : null;
		if ($body === null) {
			return [];
		}

		[$file, $node, $class] = $body;
		if ($file === null) {
			return $this->ofBody($node, $class, $read, $depth);
		}

		// A key of the place: the body itself may be freed and parsed again.
		$place = [$file, $node->getStartFilePos(), $class !== null ? $class->getName() : '', $depth];
		$key = implode(':', $place);
		if (!isset($this->bodies[$key])) {
			$files = [$file => true];
			$names = $this->ofBody(
				$node,
				$class,
				static function (string $file) use (&$files): void {
					$files[$file] = true;
				},
				$depth,
			);
			$this->bodies[$key] = [$names, array_keys($files)];
		}

		return self::known($this->bodies[$key], $read);
	}

	/**
	 * @param Function_|ClassMethod|Expr\Closure $node
	 * @param Closure(string): void $read
	 * @return Names
	 */
	private function ofBody($node, ?ClassReflection $class, Closure $read, int $depth): array
	{
		$effects = VariableEffects::of($node, $this->phpVersionId);
		$names = [];
		foreach ($effects->globals() as $effect) {
			if (in_array($effect->getKind(), self::Reads, true)) {
				continue;
			}

			$name = $effect->getName();
			$names[$name ?? self::Any] ??= [];
			if ($name === null) {
				continue;
			}

			// Of a bound variable the values it may leave the global with.
			$writes = $effect->getKind() === VariableEffect::BIND
				? $effects->flow()->reachingWritesAtExit($name)->getEffects()
				: [$effect];
			foreach ($writes as $write) {
				if (
					$write->getName() === $name
					&& in_array($write->getKind(), [VariableEffect::WRITE, VariableEffect::UPDATE], true)
				) {
					$names[$name][] = $write->getKind() === VariableEffect::WRITE ? $write->getValue() : null;
				}
			}
		}

		return self::merged($names, $this->ofCalls($effects, $class, $read, $depth + 1));
	}

	/**
	 * @param Names $names
	 * @param Names $others
	 * @return Names
	 */
	public static function merged(array $names, array $others): array
	{
		foreach ($others as $name => $values) {
			$names[$name] ??= [];
			foreach ($values as $value) {
				if (!in_array($value, $names[$name], true)) {
					$names[$name][] = $value;
				}
			}
		}

		return $names;
	}

	/**
	 * @param Closure(Expr): (ClassReflection|null) $receiverOf
	 * @param Closure(string): void $read
	 * @return array{string|null, Function_|ClassMethod|Expr\Closure, ClassReflection|null}|null the file (null: the
	 *     caller's), the body and the class of its code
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
			return [null, $call->name, $lexicalClass];
		}

		$callee = $this->passing->callee($call, $effects, $lexicalClass, $receiverOf, $read);
		$body = $callee !== null && $callee !== false ? $this->summaries->bodyOf($callee) : null;
		if ($callee === null || $callee === false || $body === null) {
			return null;
		}

		return [$body[0], $body[1], $callee instanceof FunctionReflection ? null : $callee->getDeclaringClass()];
	}

}
