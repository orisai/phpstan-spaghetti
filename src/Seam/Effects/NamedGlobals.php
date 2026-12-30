<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Seam\Effects;

use Closure;
use OriPhpstan\Trace\Facts\Reason;
use OriPhpstan\Trace\Facts\VariableEffects;
use OriPhpstan\Trace\Summary\MethodSummaries;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PHPStan\Php\PhpVersion;
use PHPStan\Reflection\ClassReflection;
use function array_keys;
use function array_push;
use function implode;

/**
 * The global variables the functions a file calls name, to read or to write them, and what there may use any.
 *
 * @phpstan-type ByName array{string, string|null, list<string>|null}
 * @phpstan-type Named array{array<string, true>, list<ByName>}
 */
final class NamedGlobals
{

	/** How many bodies deep the calls are followed. */
	private const Depth = CalledGlobals::Depth;

	private CalledBodies $called;

	private MethodSummaries $summaries;

	private int $phpVersionId;

	/** @var array<string, array{Named, list<string>}> by body, class and depth: the globals, the files read */
	private array $bodies = [];

	public function __construct(CalledBodies $called, MethodSummaries $summaries, PhpVersion $phpVersion)
	{
		$this->called = $called;
		$this->summaries = $summaries;
		$this->phpVersionId = $phpVersion->getVersionId();
	}

	/**
	 * By the calls of the file's top level and of the functions it declares there.
	 *
	 * @param Closure(Expr, VariableEffects): list<ClassReflection> $classesOf the classes the object a method of the
	 *     top level is called on may have
	 * @param Closure(string): void $read told the file of each declaration and body read
	 * @return array{array<string, true>, list<ByName>, bool} the names, the uses by name (the file, what it is, null for
	 *     an include, the names it may be, null for any), whether the top level calls what is not known
	 */
	public function ofFile(string $file, Closure $classesOf, Closure $read): array
	{
		$read($file);
		$script = $this->summaries->scriptNode($file);
		if ($script === null) {
			return [[], [], false];
		}

		$effects = VariableEffects::of($script, $this->phpVersionId);
		$named = [[], []];
		$unknown = false;
		foreach ($effects->calls() as $site) {
			$call = $site->getNode();
			$classes = ($call instanceof Expr\MethodCall || $call instanceof Expr\NullsafeMethodCall)
				&& $call->name instanceof Identifier
				? $classesOf($call->var, $effects)
				: [];
			$unknown = $unknown || !($classes !== [] || self::isNamed($call) || self::isOwnClosure($call, $effects));
			foreach ($classes !== [] ? $classes : [null] as $class) {
				$named = self::merged($named, $this->ofCall(
					$call,
					$effects,
					null,
					static fn (Expr $object): ?ClassReflection => $class,
					$read,
					0,
				));
			}
		}

		$named = self::merged($named, $this->ofDeclarations($effects, $read));

		return [$named[0], $named[1], $unknown];
	}

	/**
	 * Whether the call names what it runs, also where that is not found.
	 */
	private static function isNamed(CallLike $call): bool
	{
		if ($call instanceof FuncCall) {
			return $call->name instanceof Name || $call->name instanceof Expr\Closure;
		}

		return $call instanceof Expr\New_
			? !$call->class instanceof Expr
			: $call instanceof Expr\StaticCall && $call->class instanceof Name && $call->name instanceof Identifier;
	}

	/**
	 * Whether the call is of a variable holding a closure the file declares, whose globals are the file's reads.
	 */
	private static function isOwnClosure(CallLike $call, VariableEffects $effects): bool
	{
		return $call instanceof FuncCall
			&& $call->name instanceof Variable
			&& ScriptTypes::isClosure($call->name, $effects);
	}

	/**
	 * @param Closure(string): void $read
	 * @return Named
	 */
	private function ofDeclarations(VariableEffects $effects, Closure $read): array
	{
		$named = [[], []];
		foreach ($effects->declarations() as $declaration) {
			if ($declaration->getClass() === null) {
				$body = $declaration->effects();
				$named = self::merged($named, $this->ofCalls($body, null, $read, 0));
				$named = self::merged($named, $this->ofDeclarations($body, $read));
			}
		}

		return $named;
	}

	/**
	 * @param Closure(string): void $read
	 * @return Named
	 */
	private function ofCalls(VariableEffects $effects, ?ClassReflection $lexicalClass, Closure $read, int $depth): array
	{
		$receiverOf = static fn (Expr $object): ?ClassReflection => $object instanceof Variable && $object->name === 'this'
			? $lexicalClass
			: null;
		$named = [[], []];
		foreach ($effects->calls() as $site) {
			$named = self::merged(
				$named,
				$this->ofCall($site->getNode(), $effects, $lexicalClass, $receiverOf, $read, $depth),
			);
		}

		return $named;
	}

	/**
	 * @param Closure(Expr): (ClassReflection|null) $receiverOf
	 * @param Closure(string): void $read
	 * @return Named
	 */
	private function ofCall(
		CallLike $call,
		VariableEffects $effects,
		?ClassReflection $lexicalClass,
		Closure $receiverOf,
		Closure $read,
		int $depth
	): array
	{
		if ($depth >= self::Depth) {
			return [[], []];
		}

		$body = $this->called->of($call, $effects, $lexicalClass, $receiverOf, $read);
		if ($body === null) {
			return [[], []];
		}

		[$file, $node, $class] = $body;
		if ($file === null) {
			// The globals of a closure called in place are those of the body it is in.
			return $this->ofCalls(VariableEffects::of($node, $this->phpVersionId), $class, $read, $depth + 1);
		}

		$key = implode(':', [$file, $node->getStartFilePos(), $class !== null ? $class->getName() : '', $depth]);
		if (!isset($this->bodies[$key])) {
			$files = [$file => true];
			$bodyEffects = VariableEffects::of($node, $this->phpVersionId);
			$named = self::merged(
				self::ofBody($file, $bodyEffects),
				$this->ofCalls(
					$bodyEffects,
					$class,
					static function (string $file) use (&$files): void {
						$files[$file] = true;
					},
					$depth + 1,
				),
			);
			$this->bodies[$key] = [$named, array_keys($files)];
		}

		foreach ($this->bodies[$key][1] as $dependency) {
			$read($dependency);
		}

		return $this->bodies[$key][0];
	}

	/**
	 * @return Named
	 */
	private static function ofBody(string $file, VariableEffects $effects): array
	{
		$reads = Selection::globalsReadBy($effects);
		$names = $reads->values;
		foreach ($effects->globals() as $effect) {
			if ($effect->getName() !== null) {
				$names[$effect->getName()] = true;
			}
		}

		$byName = [];
		foreach ($reads->dynamicReads as $use) {
			$byName[] = [$file, $use['what'], $use['of']];
		}

		foreach ($effects->effects() as $effect) {
			if ($effect->getReason()->is(Reason::INCLUDE)) {
				$byName[] = [$file, null, null];

				break;
			}
		}

		return [$names, $byName];
	}

	/**
	 * @param Named $named
	 * @param Named $others
	 * @return Named
	 */
	private static function merged(array $named, array $others): array
	{
		$named[0] += $others[0];
		array_push($named[1], ...$others[1]);

		return $named;
	}

}
