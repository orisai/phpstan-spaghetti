<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Seam\Effects;

use Closure;
use OriPhpstan\Trace\Facts\Assumptions;
use OriPhpstan\Trace\Facts\ControlFlow;
use OriPhpstan\Trace\Facts\Point;
use OriPhpstan\Trace\Facts\ReachingWrites;
use OriPhpstan\Trace\Facts\Tier;
use OriPhpstan\Trace\Facts\VariableEffect;
use OriPhpstan\Trace\Facts\VariableEffects;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\Include_;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PHPStan\Reflection\ClassReflection;
use function array_chunk;
use function array_keys;
use function array_slice;
use function array_values;
use function in_array;
use function ksort;
use function max;

/**
 * Whether a read of a body may read the value an include of the body leaves a variable with, by the tracing core's
 * reaching writes of the body.
 */
final class IncludedValueReads
{

	private const Writes = [
		VariableEffect::WRITE,
		VariableEffect::MAY_WRITE,
		VariableEffect::BIND,
		VariableEffect::UPDATE,
		VariableEffect::WRITE_THROUGH,
	];

	/** Variables with assumptions of their own asked about together: the core checks the assumptions once. */
	private const AskedTogether = 16;

	/** No variable of a body. */
	private const Unnamed = "\0";

	private VariableEffects $effects;

	private ReferenceArguments $arguments;

	private bool $topLevel;

	/** @var array<Node> */
	private array $body;

	/** @var ControlFlow|null asked through copies, which keep the state of every block for each question */
	private ?ControlFlow $flow = null;

	/** @var list<array{int, int}>|null */
	private ?array $loops = null;

	/** @var array<string, array<int, VariableEffect>>|null by their order in the body */
	private ?array $byName = null;

	/** @var array<int, VariableEffect> */
	private array $unnamed = [];

	/**
	 * @var array{array<int, array{CallLike, bool, int}>, array<string, array<int, CallLike>>, list<string>}|null by
	 *     their order in the body, the calls that read or replace any global and those naming each, and the files read
	 */
	private ?array $globals = null;

	/**
	 * @param array<Node> $body
	 */
	private function __construct(VariableEffects $effects, array $body, ReferenceArguments $arguments, bool $topLevel)
	{
		$this->body = $body;
		$this->effects = $effects;
		$this->arguments = $arguments;
		$this->topLevel = $topLevel;
	}

	/**
	 * @param Stmt\ClassMethod|Stmt\Function_|Expr\Closure|Expr\ArrowFunction $function
	 * @param int|null $phpVersionId the analysed PHP version (`PHP_VERSION_ID` format)
	 */
	public static function ofFunction(
		$function,
		?int $phpVersionId,
		ReferenceArguments $arguments
	): self
	{
		return new self(VariableEffects::of($function, $phpVersionId), [$function], $arguments, false);
	}

	/**
	 * @param array<Stmt> $stmts a file's top level
	 * @param int|null $phpVersionId the analysed PHP version (`PHP_VERSION_ID` format)
	 */
	public static function ofStatements(
		array $stmts,
		?int $phpVersionId,
		ReferenceArguments $arguments
	): self
	{
		return new self(VariableEffects::ofStatements($stmts, $phpVersionId), $stmts, $arguments, true);
	}

	/**
	 * The variables of which a read of the body, or an include running later (in a loop also the same one) whose files
	 * read the variable first, may read the value the include leaves, which nothing known or unknown replaces.
	 *
	 * @param list<string> $names
	 * @param Closure(Include_, string): (bool|null) $writes whether another include of the body surely writes the
	 *     variable (true), may write it (null) or never does (false)
	 * @param Closure(Include_, string): bool $readsFirst whether an include's files may read the variable before
	 *     writing it
	 * @param ClassReflection|null $lexicalClass the class whose code the body is, null for a function or a top level
	 * @param Closure(string): void $read told the file of each declaration of a callee read
	 * @return array<string, true>
	 */
	public function reachRead(
		Include_ $include,
		array $names,
		Closure $writes,
		Closure $readsFirst,
		?ClassReflection $lexicalClass,
		Closure $read
	): array
	{
		if ($names === [] || $this->flow()->isOpen()) {
			return [];
		}

		// What ends before the include and any loop around it runs before it only.
		$from = $this->loopAround($include)[0];
		$isInLoop = $from !== $include->getStartFilePos();
		$sameAnswers = [];
		$ownAnswers = [];
		foreach ($names as $name) {
			$tiers = [];
			$globalTiers = [];
			$readsAt = [];
			$includes = [];
			$onlyRead = true;
			foreach ($this->effectsOn($name) as $effect) {
				$operation = $effect->getPoint()->getNode();
				$onlyRead = $onlyRead && (
					in_array($effect->getKind(), [VariableEffect::READ, VariableEffect::GUARDED_READ], true)
					|| (
						$effect->getKind() === VariableEffect::MAY_WRITE
						&& ($operation instanceof Include_ || $operation instanceof CallLike)
					)
				);
				if ($this->arguments->isRead($effect, $this->effects, $lexicalClass, $read)) {
					$readsAt[] = $effect->getPoint();

					continue;
				}

				if ($effect->getKind() !== VariableEffect::MAY_WRITE) {
					continue;
				}

				if ($operation === $include) {
					if ($isInLoop) {
						$includes[] = $include;
					}

					continue;
				}

				if ($operation instanceof Include_) {
					$includes[] = $operation;
					$written = $writes($operation, $name);
					$tiers[] = [
						$operation,
						$written === true ? Tier::CERTAIN : ($written === null ? Tier::POSSIBLE : Tier::NEVER),
					];
				} elseif ($operation instanceof CallLike) {
					$tiers[] = [
						$operation,
						$effect->getName() === null
							? Tier::CERTAIN
							: $this->arguments->writes($operation, $name, $this->effects, $lexicalClass, $read),
					];
				} elseif ($operation instanceof Expr\Eval_) {
					$tiers[] = [$operation, Tier::CERTAIN];
				}
			}

			$calls = $this->topLevel ? $this->callsOnGlobal($name, $lexicalClass, $read) : [];
			foreach ($calls as [$call, $isRead, $tier]) {
				if ($tier !== Tier::NEVER) {
					$globalTiers[] = [$call, $tier];
					$onlyRead = false;
				}

				if ($isRead) {
					$readsAt[] = $call;
				}
			}

			foreach ($tiers as [, $tier]) {
				$onlyRead = $onlyRead && $tier === Tier::NEVER;
			}

			$asked = [];
			foreach ($readsAt as $at) {
				if (self::end($at) >= $from) {
					$asked[] = $at;
				}
			}

			foreach ($includes as $later) {
				if ($later->getEndFilePos() >= $from) {
					$asked[] = $later;
				}
			}

			if ($asked === []) {
				continue;
			}

			if ($onlyRead) {
				$sameAnswers[] = [$name, $asked, $tiers, []];
			} else {
				$ownAnswers[] = [$name, $asked, $tiers, $globalTiers];
			}
		}

		$reached = [];
		// Where a variable the body only reads may have the value does not depend on its name.
		$assumptions = $this->assume($include, array_slice($sameAnswers, 0, 1), true);
		$flow = clone $this->flow();
		foreach ($sameAnswers as [$name, $asked]) {
			if ($this->isReached($include, $name, $asked, $readsFirst, $flow, self::Unnamed, $assumptions)) {
				$reached[$name] = true;
			}
		}

		foreach (array_chunk($ownAnswers, self::AskedTogether) as $answers) {
			$assumptions = $this->assume($include, $answers, false);
			$flow = clone $this->flow();
			foreach ($answers as [$name, $asked]) {
				if ($this->isReached(
					$include,
					$name,
					$asked,
					$readsFirst,
					$flow,
					$name,
					$assumptions,
				)) {
					$reached[$name] = true;
				}
			}
		}

		return $reached;
	}

	/**
	 * @param list<Node|Point> $asked where the value matters
	 * @param Closure(Include_, string): bool $readsFirst
	 * @param string $of the variable to ask about
	 */
	private function isReached(
		Include_ $include,
		string $name,
		array $asked,
		Closure $readsFirst,
		ControlFlow $flow,
		string $of,
		Assumptions $assumptions
	): bool
	{
		foreach ($asked as $at) {
			if (
				(!$at instanceof Include_ || $readsFirst($at, $name))
				&& self::reaches($flow->reachingWrites($at, $of, $assumptions), $include)
			) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param list<array{string, list<Node|Point>, list<array{Node, int}>, list<array{Node, int}>}> $answers a variable,
	 *     where it is asked about, how surely each other operation writes it, how surely the calls write it as a global
	 */
	private function assume(Include_ $include, array $answers, bool $unnamed): Assumptions
	{
		$assumptions = Assumptions::none();
		foreach ($answers as [$name, , $tiers, $globalTiers]) {
			$of = $unnamed ? self::Unnamed : $name;
			$assumptions = $assumptions->with($include, $of, Tier::CERTAIN);
			foreach ($tiers as [$operation, $tier]) {
				$assumptions = $assumptions->with($operation, $of, $tier);
			}

			foreach ($globalTiers as [$call, $tier]) {
				$known = $assumptions->tierAt($call, $of) ?? Tier::NEVER;
				$assumptions = $assumptions->with($call, $of, max($known, $tier));
			}
		}

		return $assumptions;
	}

	/**
	 * @param Node|Point $at
	 */
	private static function end($at): int
	{
		return ($at instanceof Point ? $at->getNode() : $at)->getEndFilePos();
	}

	/**
	 * @return array{int, int} the start and end of the outermost loop around the include, else its own
	 */
	private function loopAround(Include_ $include): array
	{
		$around = [$include->getStartFilePos(), $include->getEndFilePos()];
		foreach ($this->loops() as [$from, $to]) {
			if ($from <= $around[0] && $to >= $around[1]) {
				$around = [$from, $to];
			}
		}

		return $around;
	}

	/**
	 * The calls that may read or replace the global, as `ReferenceArguments::global()` answers for them.
	 *
	 * @param Closure(string): void $read
	 * @return list<array{CallLike, bool, int}>
	 */
	private function callsOnGlobal(string $name, ?ClassReflection $lexicalClass, Closure $read): array
	{
		if ($this->globals === null) {
			$files = [];
			$collect = static function (string $file) use (&$files): void {
				$files[$file] = true;
			};
			$calls = [];
			$named = [];
			foreach ($this->effects->calls() as $index => $site) {
				$call = $site->getNode();
				$answer = $this->arguments->global($call, self::Unnamed, $this->effects, $lexicalClass, $collect);
				if ($answer !== [false, Tier::NEVER]) {
					$calls[$index] = [$call, $answer[0], $answer[1]];
				}

				foreach ($this->arguments->globalNames(
					$call,
					$this->effects,
					$lexicalClass,
					$collect,
				) as $mentioned => $_) {
					$named[$mentioned][$index] = $call;
				}
			}

			$this->globals = [$calls, $named, array_keys($files)];
		}

		[$calls, $named, $files] = $this->globals;
		foreach ($files as $file) {
			$read($file);
		}

		if (!isset($named[$name])) {
			return array_values($calls);
		}

		foreach ($named[$name] as $index => $call) {
			$calls[$index] = [$call, ...$this->arguments->global($call, $name, $this->effects, $lexicalClass, $read)];
		}

		ksort($calls);

		return array_values($calls);
	}

	/**
	 * @return array<int, VariableEffect> as `VariableEffects::effectsOn()`
	 */
	private function effectsOn(string $name): array
	{
		if ($this->byName === null) {
			$this->byName = [];
			foreach ($this->effects->effects() as $index => $effect) {
				if ($effect->getName() === null) {
					$this->unnamed[$index] = $effect;
				} else {
					$this->byName[$effect->getName()][$index] = $effect;
				}
			}
		}

		$effects = ($this->byName[$name] ?? []) + $this->unnamed;
		ksort($effects);

		return $effects;
	}

	/**
	 * Whether every variable the body may have assigned (`Selection::isTarget()`) when the include runs is one of the
	 * names: false where another include or a write of a variable the body does not name may run before it.
	 *
	 * @param array<string, true>|null $names null for any
	 */
	public function assignsOnly(Include_ $include, ?array $names): bool
	{
		$flow = clone $this->flow();
		$others = [];
		foreach ($this->effects->effects() as $effect) {
			$name = $effect->getName();
			if ($name !== null) {
				if ($names !== null && !isset($names[$name]) && Selection::isTarget($effect)) {
					$others[$name] = $name;
				}

				continue;
			}

			if (
				in_array($effect->getKind(), self::Writes, true)
				&& $effect->getTier() !== Tier::NEVER
				&& $effect->getPoint()->getNode() !== $include
				&& $flow->ranBefore($effect->getPoint(), $include) !== Tier::NEVER
			) {
				return false;
			}
		}

		foreach ($this->mayRunBefore($include, $others) as $name) {
			$writes = $flow->reachingWrites($include, $name);
			if ($writes->getPartial() !== []) {
				return false;
			}

			foreach ($writes->getEffects() as $effect) {
				if ($effect->getName() === $name && Selection::isTarget($effect)) {
					return false;
				}
			}
		}

		return true;
	}

	/**
	 * The names without those the body names only where it is after the include and any loop around it.
	 *
	 * @param array<string, string> $names
	 * @return array<string, string>
	 */
	private function mayRunBefore(Include_ $include, array $names): array
	{
		if ($this->flow()->isOpen()) {
			return $names;
		}

		$end = $this->loopAround($include)[1];
		$before = [];
		foreach ($this->effects->effects() as $effect) {
			$name = $effect->getName();
			if (
				$name !== null
				&& isset($names[$name])
				&& (
					in_array($effect->getKind(), [VariableEffect::BIND, VariableEffect::EXPOSED], true)
					|| $effect->getPoint()->getNode()->getStartFilePos() <= $end
				)
			) {
				$before[$name] = $name;
			}
		}

		return $before;
	}

	/**
	 * @return list<array{int, int}> the start and end of each loop of the body
	 */
	private function loops(): array
	{
		if ($this->loops === null) {
			$this->loops = [];
			$isLoop = static fn (Node $node): bool => $node instanceof Stmt\For_
				|| $node instanceof Stmt\Foreach_
				|| $node instanceof Stmt\While_
				|| $node instanceof Stmt\Do_;
			foreach ((new NodeFinder())->find($this->body, $isLoop) as $loop) {
				$this->loops[] = [$loop->getStartFilePos(), $loop->getEndFilePos()];
			}
		}

		return $this->loops;
	}

	private function flow(): ControlFlow
	{
		if ($this->flow === null) {
			$this->flow = $this->effects->flow();
			// Answered before the copies are made, which share what the flow learnt of the whole body.
			foreach ($this->effects->calls() as $site) {
				$assumptions = Assumptions::none()->with($site->getNode(), self::Unnamed, Tier::CERTAIN);
				$this->flow->reachingWrites($site->getNode(), self::Unnamed, $assumptions);

				break;
			}
		}

		return $this->flow;
	}

	/**
	 * Whether the include's value is among the writes, which no unknown write joins.
	 */
	private static function reaches(ReachingWrites $writes, Include_ $include): bool
	{
		if ($writes->getPartial() !== []) {
			return false;
		}

		$reached = false;
		foreach ($writes->getWrites() as $write) {
			$effect = $write->getEffect();
			if ($write->getAssumedAt() === $include) {
				$reached = true;
			} elseif ($effect !== null && $effect->getKind() === VariableEffect::MAY_WRITE) {
				return false;
			}
		}

		return $reached;
	}

}
