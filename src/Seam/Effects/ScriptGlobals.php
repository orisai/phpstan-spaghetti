<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Seam\Effects;

use Closure;
use OriPhpstan\Trace\Facts\Assumptions;
use OriPhpstan\Trace\Facts\ControlFlow;
use OriPhpstan\Trace\Facts\Point;
use OriPhpstan\Trace\Facts\Tier;
use OriPhpstan\Trace\Facts\VariableEffect;
use OriPhpstan\Trace\Facts\VariableEffects;
use OriPhpstan\Trace\Summary\MethodSummaries;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Include_;
use PHPStan\Php\PhpVersion;
use PHPStan\Reflection\ClassReflection;
use function array_values;
use function in_array;

/**
 * What the top level of a file, by its source alone, has run before an include or a read of a variable: the global
 * variables the calls may define, as CalledGlobals names them, and the positions of the includes.
 *
 * @phpstan-type Ran array{Names, list<int>}
 * @phpstan-import-type Names from CalledGlobals
 */
final class ScriptGlobals
{

	private const Reads = [VariableEffect::READ, VariableEffect::UPDATE, VariableEffect::WRITE_THROUGH];

	private MethodSummaries $summaries;

	private CalledGlobals $called;

	private UnseenCalls $unseen;

	private int $phpVersionId;

	public function __construct(
		MethodSummaries $summaries,
		CalledGlobals $called,
		UnseenCalls $unseen,
		PhpVersion $phpVersion
	)
	{
		$this->unseen = $unseen;
		$this->summaries = $summaries;
		$this->called = $called;
		$this->phpVersionId = $phpVersion->getVersionId();
	}

	/**
	 * @param int $position where the include starts
	 * @param (Closure(Expr): list<ClassReflection>)|null $classesOf the classes an object a call names may have
	 * @param Closure(string): void $read told each file read
	 * @return Ran|null null for an include in a function
	 */
	public function beforeInclude(string $file, int $position, ?Closure $classesOf, Closure $read): ?array
	{
		$read($file);
		$effects = $this->effectsOf($file);
		foreach (self::includes($effects) as $include) {
			if ($include->getStartFilePos() === $position) {
				return $this->ranBefore($file, $include, $effects, $effects->flow(), $classesOf, $read);
			}
		}

		return null;
	}

	/**
	 * Before each read of the variable no write of the file reaches.
	 *
	 * @param Closure(string): void $read
	 * @return list<Ran>
	 */
	public function beforeReads(string $file, string $name, Closure $read): array
	{
		$read($file);
		$effects = $this->effectsOf($file);
		$flow = $effects->flow();
		$ran = [];
		foreach ($effects->effectsOn($name) as $effect) {
			if (
				$effect->getName() === $name
				&& in_array($effect->getKind(), self::Reads, true)
				&& $flow->reachingWrites($effect->getPoint(), $name)->getEffects() === []
			) {
				$ran[] = $this->ranBefore($file, $effect->getPoint(), $effects, $flow, null, $read);
			}
		}

		return $ran;
	}

	/**
	 * What may have given the variable the value the file ends with, besides the file's own writes.
	 *
	 * @param Closure(string): void $read
	 * @return array{list<Expr|null>, list<int>} the values its calls assign to the global, the includes' positions
	 */
	public function atEnd(string $file, string $name, Closure $read): array
	{
		$read($file);
		$effects = $this->effectsOf($file);
		$flow = $effects->flow();
		$none = static fn (Expr $object): array => [];
		$values = [];
		foreach ($effects->calls() as $site) {
			$call = $site->getNode();
			$assigned = $this->called->ofCall($file, $call, $effects, $none, $read)[$name] ?? [];
			if ($assigned !== [] && self::reachesEnd($call, $name, $flow)) {
				$values = [...$values, ...$assigned];
			}
		}

		$includes = [];
		foreach (self::includes($effects) as $include) {
			if (self::reachesEnd($include, $name, $flow)) {
				$includes[] = $include->getStartFilePos();
			}
		}

		return [$values, $includes];
	}

	private static function reachesEnd(Node $operation, string $name, ControlFlow $flow): bool
	{
		$writes = $flow->reachingWritesAtExit($name, Assumptions::none()->with($operation, $name, Tier::POSSIBLE));
		foreach ($writes->getWrites() as $write) {
			if ($write->getAssumedAt() === $operation) {
				return true;
			}
		}

		return false;
	}

	private function effectsOf(string $file): VariableEffects
	{
		$script = $this->summaries->scriptNode($file);

		return $script !== null
			? VariableEffects::of($script, $this->phpVersionId)
			: VariableEffects::ofStatements([], $this->phpVersionId);
	}

	/**
	 * @param Node|Point $at
	 * @param (Closure(Expr): list<ClassReflection>)|null $classesOf
	 * @param Closure(string): void $read
	 * @return Ran
	 */
	private function ranBefore(
		string $file,
		$at,
		VariableEffects $effects,
		ControlFlow $flow,
		?Closure $classesOf,
		Closure $read
	): array
	{
		$names = [];
		foreach ($effects->calls() as $site) {
			$call = $site->getNode();
			if ($flow->ranBefore($call, $at) === Tier::NEVER) {
				continue;
			}

			$names = CalledGlobals::merged($names, $this->called->ofCall(
				$file,
				$call,
				$effects,
				$classesOf ?? static fn (Expr $object): array => [],
				$read,
			));
		}

		foreach ($this->unseen->conversionsOf($file, $effects, $read) as $object) {
			if ($flow->ranBefore($object, $at) !== Tier::NEVER) {
				$names = CalledGlobals::merged($names, CalledGlobals::ofConversion());
			}
		}

		$includes = [];
		foreach (self::includes($effects) as $include) {
			if ($flow->ranBefore($include, $at) !== Tier::NEVER) {
				$includes[] = $include->getStartFilePos();
			}
		}

		return [$names, $includes];
	}

	/**
	 * @return list<Include_>
	 */
	private static function includes(VariableEffects $effects): array
	{
		$includes = [];
		foreach ($effects->effects() as $effect) {
			$node = $effect->getPoint()->getNode();
			if ($node instanceof Include_) {
				$includes[$node->getStartFilePos()] = $node;
			}
		}

		return array_values($includes);
	}

}
