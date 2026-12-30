<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Seam\Effects;

use OriPhpstan\Spaghetti\Summary\ScopeVariables;
use OriPhpstan\Trace\Facts\ControlFlow;
use OriPhpstan\Trace\Facts\ReachingWrites;
use OriPhpstan\Trace\Facts\Reason;
use OriPhpstan\Trace\Facts\StoppingPoint;
use OriPhpstan\Trace\Facts\Tier;
use OriPhpstan\Trace\Facts\VariableEffect;
use OriPhpstan\Trace\Facts\VariableEffects;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeFinder;
use SplObjectStorage;
use function count;
use function in_array;
use function is_string;
use function ksort;
use function serialize;

/**
 * Where the values of a top level's variables on entry reach, asked of one copy of the flow: the tracing core keeps the
 * states of the variables asked about, dropped with the copy.
 *
 * @phpstan-import-type Origins from ReadVariables
 */
final class EntryReaches
{

	private const Other = "\0";

	private const Nothing = 0;

	private const ByName = 1;

	private const ByInclude = 2;

	private const ByArgument = 3;

	private const Defining = 4;

	/** The origins kept for the next variable the same writes reach. */
	private const KeptOrigins = 1_024;

	private const Unchanging = [VariableEffect::READ, VariableEffect::GUARDED_READ];

	/** @var array<string, true> the names of which an effect other than an overwrite may see the value on entry */
	public array $reads = [];

	/** @var array<string, true> those of them where it may be the value the includer passes, not what an unset() left */
	public array $readsPassed = [];

	/** @var array<string, true> the names whose value on entry reaches a read, a doc tag, the end or a return */
	public array $forwards = [];

	/**
	 * Gives the read set its origins and what is assigned before the includes and the reads by name, too.
	 *
	 * @param list<FilePart> $parts
	 */
	public static function of(VariableEffects $effects, ControlFlow $flow, array $parts, ReadVariables $read): self
	{
		$reaches = new self();
		$byName = [];
		$changed = [];
		$captured = [];
		$includes = [];
		foreach ($effects->effects() as $index => $effect) {
			$include = $effect->getPoint()->getNode();
			if ($include instanceof Expr\Include_) {
				$includes[$include->getStartFilePos()] ??= $include;
			}

			$name = $effect->getName();
			if ($name === null) {
				continue;
			}

			$byName[$name][$index] = $effect;
			if (!in_array($effect->getKind(), self::Unchanging, true)) {
				$changed[$name] = true;
			}

			if ($effect->getReason()->is(Reason::CLOSURE_USE, 'byReference')) {
				$captured[$name][] = $effect;
			}
		}

		foreach ($effects->effects() as $effect) {
			// Answered before the copy is made, which shares what the flow learnt of the whole body.
			$flow->reachingWritesBefore($effect, self::Other);

			break;
		}

		$flow = clone $flow;
		$tags = self::tags($parts);
		$ends = self::stops($flow, [StoppingPoint::END, StoppingPoint::RETURN]);
		$throws = self::stops($flow, [StoppingPoint::THROW]);
		$dynamicReads = self::dynamicReads($flow, $parts, $read);
		$assigned = [];
		foreach ($dynamicReads as $position => $_) {
			$assigned[$position] = [];
		}

		/** @var SplObjectStorage<VariableEffect, array{bool, int, int}> $sources */
		$sources = new SplObjectStorage();
		/** @var SplObjectStorage<ReachingWrites, Origins> $known */
		$known = new SplObjectStorage();
		$others = [];
		$distinct = [];
		foreach ($includes as $position => $include) {
			$others[$position] = self::origins(
				$flow,
				$flow->reachingWrites($include, self::Other),
				$include,
				[],
				$sources,
			);
			$read->assignedBefore[$position] = [];
			$read->includeOrigins[$position] = ['' => self::shared($others[$position], $distinct, $read)];
		}

		$origins = [];
		foreach (ScopeVariables::names($read->names + $byName + $tags) as $name) {
			// Every variable nothing changes by name is as one the body does not name.
			$asked = isset($changed[$name]) ? $name : self::Other;
			foreach ($byName[$name] ?? [] as $index => $effect) {
				$kind = $effect->getKind();
				$variable = $effect->getVariable();
				$origin = $variable !== null && ($kind === VariableEffect::READ || $kind === VariableEffect::UPDATE);
				$entry = !isset($reaches->readsPassed[$name])
					&& $effect->getTier() !== Tier::NEVER
					&& !self::overwrites($effect);
				if (!$origin && !$entry) {
					continue;
				}

				$writes = $flow->reachingWritesBefore($effect, $asked);
				$enters = self::enters($writes);
				if ($entry && $enters) {
					$reaches->reads[$name] = true;
				}

				if ($entry && self::passedReaches($writes)) {
					$reaches->readsPassed[$name] = true;
				}

				if ($origin) {
					$origins[$index] = [
						$variable->getStartFilePos(),
						self::origins($flow, $writes, $effect->getPoint()->getNode(), $captured[$name] ?? [], $sources),
						$enters,
					];
				}
			}

			if (
				isset($reaches->reads[$name])
				|| self::isTagged($flow, $tags[$name] ?? [], $asked)
				|| (isset($read->names[$name]) && self::reachesAny($flow, $ends, $asked))
			) {
				$reaches->forwards[$name] = true;
			}

			if (!isset($read->names[$name])) {
				continue;
			}

			if (self::reachesAny($flow, $throws, $asked)) {
				$read->thrown[$name] = true;
			}

			foreach ($dynamicReads as $position => $node) {
				if (!self::enters($flow->reachingWrites($node, $asked))) {
					$assigned[$position][$name] = true;
				}
			}

			foreach ($includes as $position => $include) {
				$writes = $flow->reachingWrites($include, $asked);
				if (!self::enters($writes)) {
					$read->assignedBefore[$position][$name] = true;
				}

				if (isset($captured[$name])) {
					$origin = self::origins($flow, $writes, $include, $captured[$name], $sources);
				} else {
					$origin = $known[$writes] ?? null;
					if ($origin === null) {
						if (count($known) === self::KeptOrigins) {
							/** @var SplObjectStorage<ReachingWrites, Origins> $known */
							$known = new SplObjectStorage();
						}

						$origin = self::origins($flow, $writes, $include, [], $sources);
						$known[$writes] = $origin;
					}
				}

				if ($origin !== $others[$position]) {
					$read->includeOrigins[$position][$name] = self::shared($origin, $distinct, $read);
				}
			}
		}

		foreach ($assigned as $position => $names) {
			$use = $read->dynamicReads[$position];
			$use['assigned'] = $names;
			$read->dynamicReads[$position] = $use;
		}

		ksort($origins);
		foreach ($origins as [$position, $origin, $enters]) {
			$read->readOrigins[$position] ??= $origin;
			if (
				!$enters
				&& $read->readOrigins[$position]['byName'] === []
				&& $read->readOrigins[$position]['includes'] === []
			) {
				$read->settled[$position] = true;
			}
		}

		return $reaches;
	}

	/**
	 * @param Origins $origin
	 * @param array<string, int> $distinct
	 * @return int its index in `ReadVariables::$distinctOrigins`
	 */
	private static function shared(array $origin, array &$distinct, ReadVariables $read): int
	{
		$key = serialize($origin);
		if (!isset($distinct[$key])) {
			$distinct[$key] = count($read->distinctOrigins);
			$read->distinctOrigins[] = $origin;
		}

		return $distinct[$key];
	}

	/**
	 * @param list<FilePart> $parts
	 * @return array<string, list<Node>> where the top level's doc tags name each variable
	 */
	private static function tags(array $parts): array
	{
		$tags = [];
		foreach ($parts as $part) {
			foreach ($part->annotations as $annotation) {
				$name = $annotation->getName();
				if ($name !== null) {
					$tags[$name][] = $annotation->getPoint()->getNode();
				}
			}
		}

		return $tags;
	}

	/**
	 * @param list<Node> $tagged
	 */
	private static function isTagged(ControlFlow $flow, array $tagged, string $name): bool
	{
		foreach ($tagged as $node) {
			if (!$flow->knows($node) || self::enters($flow->reachingWrites($node, $name))) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param list<FilePart> $parts
	 * @return array<int, Node> by position, the reads by name at the top level
	 */
	private static function dynamicReads(ControlFlow $flow, array $parts, ReadVariables $read): array
	{
		if ($read->dynamicReads === []) {
			return [];
		}

		$uses = static fn (Node $node): bool => (
			($node instanceof Expr\Variable && !is_string($node->name))
			|| ($node instanceof Expr\FuncCall && $node->name instanceof Node\Name)
			|| $node instanceof Expr\Eval_
		)
			&& isset($read->dynamicReads[$node->getStartFilePos()])
			&& !$read->dynamicReads[$node->getStartFilePos()]['global'];
		$reads = [];
		foreach ($parts as $part) {
			foreach ($part->stmt !== null ? (new NodeFinder())->find([$part->stmt], $uses) : [] as $node) {
				if ($flow->knows($node)) {
					$reads[$node->getStartFilePos()] = $node;
				}
			}
		}

		return $reads;
	}

	/**
	 * @param list<VariableEffect> $captured the captures of the variable by reference, which define it
	 * @param SplObjectStorage<VariableEffect, array{bool, int, int}> $sources source() of the writes seen
	 * @return Origins
	 */
	private static function origins(
		ControlFlow $flow,
		ReachingWrites $writes,
		Node $at,
		array $captured,
		SplObjectStorage $sources
	): array
	{
		$passed = $writes->getPartial() !== [];
		$unset = false;
		$defined = false;
		$byName = [];
		$arguments = [];
		$includes = [];
		foreach ($writes->getWrites() as $reaching) {
			$write = $reaching->getEffect();
			if ($write === null) {
				$passed = $passed || $reaching->isUndefined();

				continue;
			}

			[$undefines, $kind, $position] = $sources[$write] ??= self::source($write);
			$unset = $unset || $undefines;
			if ($kind === self::ByName) {
				$byName[] = $position;
			} elseif ($kind === self::ByInclude) {
				$includes[] = $position;
			} elseif ($kind === self::ByArgument) {
				$arguments[] = $position;
			} elseif ($kind === self::Defining) {
				$defined = true;
			}
		}

		foreach ($writes->getPartial() !== [] ? $captured : [] as $capture) {
			if ($flow->ranBefore($capture->getPoint(), $at) !== Tier::NEVER) {
				$defined = true;
			}
		}

		return [
			'unset' => !$passed && $unset,
			'defined' => $defined,
			'byName' => $byName,
			'arguments' => $arguments,
			'includes' => $includes,
		];
	}

	/**
	 * @return array{bool, int, int} whether it is an unset() of the variable, what it gives an origin and its position
	 */
	private static function source(VariableEffect $write): array
	{
		$name = $write->getName();
		$undefines = $name !== null && $write->getKind() === VariableEffect::UNSET;
		if ($write->getTier() === Tier::NEVER) {
			return [$undefines, self::Nothing, 0];
		}

		$variable = $write->getVariable();
		$node = $write->getPoint()->getNode();
		if ($name === null) {
			return $node instanceof Expr\Include_
				? [$undefines, self::ByInclude, $node->getStartFilePos()]
				: [$undefines, self::ByName, ($variable ?? $node)->getStartFilePos()];
		}

		if ($variable !== null && $write->getReason()->is(Reason::BY_REFERENCE)) {
			return [$undefines, self::ByArgument, $variable->getStartFilePos()];
		}

		return [$undefines, Selection::defines($write) ? self::Defining : self::Nothing, 0];
	}

	/**
	 * Whether the value the includer passes may be the value where the writes reach.
	 */
	private static function passedReaches(ReachingWrites $writes): bool
	{
		if ($writes->getPartial() !== []) {
			return true;
		}

		foreach ($writes->getWrites() as $write) {
			if ($write->isUndefined()) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param list<string> $kinds
	 * @return list<StoppingPoint>
	 */
	private static function stops(ControlFlow $flow, array $kinds): array
	{
		$stops = [];
		foreach ($flow->stoppingPoints() as $stop) {
			if (in_array($stop->getKind(), $kinds, true) && $stop->getRuns() !== Tier::NEVER) {
				$stops[] = $stop;
			}
		}

		return $stops;
	}

	/**
	 * Whether the value on entry may be the variable's value at one of the stopping points.
	 *
	 * @param list<StoppingPoint> $stops
	 */
	private static function reachesAny(ControlFlow $flow, array $stops, string $name): bool
	{
		foreach ($stops as $stop) {
			if (self::enters($flow->reachingWritesAtStop($stop, $name))) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the value on entry may matter where the writes reach: it may be the value, a reference may change it, or
	 * the variable may be undefined there (unset), where PHPStan reports a read only of a variable defined on entry.
	 */
	private static function enters(ReachingWrites $writes): bool
	{
		return $writes->getPartial() !== [] || $writes->getUndefined() !== Tier::NEVER;
	}

	private static function overwrites(VariableEffect $effect): bool
	{
		$reason = $effect->getReason();

		return $effect->getKind() === VariableEffect::UNSET
			|| (
				$effect->getKind() === VariableEffect::WRITE
				&& (
					$reason->is(Reason::ASSIGN)
					|| $reason->is(Reason::LIST)
					|| $reason->is(Reason::FOREACH)
					|| $reason->is(Reason::CATCH)
				)
			);
	}

}
