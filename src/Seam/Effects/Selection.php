<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Seam\Effects;

use OriPhpstan\Spaghetti\Summary\ScopeVariables;
use OriPhpstan\Trace\Facts\Call;
use OriPhpstan\Trace\Facts\ControlFlow;
use OriPhpstan\Trace\Facts\Declaration;
use OriPhpstan\Trace\Facts\Place;
use OriPhpstan\Trace\Facts\PlaceStep;
use OriPhpstan\Trace\Facts\ReachingWrites;
use OriPhpstan\Trace\Facts\Reason;
use OriPhpstan\Trace\Facts\StoppingPoint;
use OriPhpstan\Trace\Facts\Tier;
use OriPhpstan\Trace\Facts\VariableEffect;
use OriPhpstan\Trace\Facts\VariableEffects;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;
use function count;
use function in_array;
use function is_string;
use function spl_object_id;
use function usort;

/**
 * This package's read and write sets of a file's top level, as named selections over the tracing core's variable
 * effects.
 *
 * @phpstan-import-type Origins from ReadVariables
 */
final class Selection
{

	private const NamesOp = 0;

	private const ArgumentOp = 1;

	private const UnsetOp = 2;

	private const IncludeOp = 3;

	private const AllOp = 4;

	private const Names = 1;

	private const Values = 2;

	private const Unordered = 4;

	private const VariableVariable = 'a variable variable';

	private const WriteKinds = [
		VariableEffect::WRITE,
		VariableEffect::WRITE_THROUGH,
		VariableEffect::UPDATE,
		VariableEffect::BIND,
	];

	/**
	 * The write set of the per-file facts: the targets of writes, unset() and bindings, every argument of a call, all for
	 * a write by name.
	 *
	 * @param list<FilePart> $parts
	 */
	public static function writtenAsPerFileFacts(VariableEffects $effects, array $parts): WrittenVariables
	{
		$ops = [];
		foreach ($parts as $index => $part) {
			if ($part->stmt !== null) {
				self::writeOps($effects->effectsIn([$part->stmt]), $part->calls, $index, $ops);
			}
		}

		self::sort($ops);
		$written = new WrittenVariables();
		foreach ($ops as [, , , , $op, $name, $line]) {
			if ($op === self::AllOp || ($name === null && $op !== self::IncludeOp)) {
				$written->all = true;
			} elseif ($op === self::NamesOp) {
				$written->names[$name] = true;
				$written->lines[$name][$line] = true;
			} elseif ($op === self::ArgumentOp) {
				$written->arguments[$name] = true;
			} elseif ($op === self::UnsetOp) {
				$written->unset[$name] = true;
			} else {
				$written->includeLines[$line] = true;
			}
		}

		return $written;
	}

	/**
	 * The read sets of the per-file facts: every name the top level and its arrow functions mention, and the values among
	 * them with what a closure's `use` and a function's `global` and `$GLOBALS` read; all for a read by name.
	 *
	 * @param list<FilePart> $parts
	 */
	public static function readAsPerFileFacts(VariableEffects $effects, array $parts): ReadVariables
	{
		$read = new ReadVariables();
		$ops = [];
		foreach ($parts as $index => $part) {
			if ($part->stmt !== null) {
				self::readOps($effects->effectsIn([$part->stmt]), $part->calls, [], $index, $ops, $read);
			}

			self::annotationOps($part->annotations, $index, $ops);
			foreach ($part->declarations as $declaration) {
				self::declaredReads($declaration, [], $index, $ops, $read);
			}
		}

		[$read->globals, $read->dynamicGlobals] = self::globalsReadInAFunction($effects);
		self::sort($ops);
		$flow = $effects->flow();
		[$fromEntry, $firstFromEntry] = $flow->isOpen() ? [null, null] : self::readFromEntry($effects, $flow);
		$tagged = $flow->isOpen() ? [] : self::taggedFromEntry($flow, $parts);
		$ends = $flow->isOpen() ? [] : self::ends($flow);
		foreach ($ops as [, , , , $name, $kind]) {
			if (($kind & self::Names) !== 0) {
				$read->names[$name] = true;
			}

			if (($kind & self::Values) === 0) {
				continue;
			}

			if ($fromEntry === null || ($kind & self::Unordered) !== 0 || isset($fromEntry[$name])) {
				$read->values[$name] = true;
			}

			if (($kind & self::Unordered) === 0 && ($firstFromEntry === null || isset($firstFromEntry[$name]))) {
				$read->readFirst[$name] = true;
			}
		}

		foreach ($ops as [, , , , $name, $kind]) {
			if (
				($kind & self::Names) !== 0
				&& !isset($read->forwarded[$name])
				&& (
					$fromEntry === null
					|| ($kind & self::Unordered) !== 0
					|| isset($fromEntry[$name])
					|| isset($tagged[$name])
					|| self::reachesAnEnd($flow, $ends, $name)
				)
			) {
				$read->forwarded[$name] = true;
			}
		}

		$read->defined = self::definedNames($effects);
		if ($fromEntry !== null) {
			$captured = self::capturedByReference($effects);
			$read->readOrigins = self::readOrigins($effects, $flow, $captured);
			[$read->assignedBefore, $read->includeOrigins] = self::beforeIncludes(
				$effects,
				$flow,
				$read->names,
				$captured,
			);
		}

		return $read;
	}

	/**
	 * The names of which a top-level effect other than an overwrite may see the value on entry.
	 *
	 * @return array{array<string, true>, array<string, true>} the names, and those of them where the value the includer
	 *     passes may be seen, not the variable an unset() left undefined
	 */
	private static function readFromEntry(VariableEffects $effects, ControlFlow $flow): array
	{
		$names = [];
		$passed = [];
		foreach ($effects->effects() as $effect) {
			$name = $effect->getName();
			if (
				$name === null
				|| isset($passed[$name])
				|| $effect->getTier() === Tier::NEVER
				|| self::overwrites($effect)
			) {
				continue;
			}

			$writes = $flow->reachingWritesBefore($effect);
			if (self::entryReaches($writes)) {
				$names[$name] = true;
			}

			if (self::passedReaches($writes)) {
				$passed[$name] = true;
			}
		}

		return [$names, $passed];
	}

	/**
	 * @param array<string, list<VariableEffect>> $captured
	 * @return array<int, Origins>
	 */
	private static function readOrigins(VariableEffects $effects, ControlFlow $flow, array $captured): array
	{
		$origins = [];
		foreach ($effects->effects() as $effect) {
			$variable = $effect->getVariable();
			$name = $effect->getName();
			$kind = $effect->getKind();
			if (
				$variable === null
				|| $name === null
				|| ($kind !== VariableEffect::READ && $kind !== VariableEffect::UPDATE)
			) {
				continue;
			}

			$origins[$variable->getStartFilePos()] ??= self::origins(
				$flow,
				$flow->reachingWritesBefore($effect),
				$effect->getPoint()->getNode(),
				$captured[$name] ?? [],
			);
		}

		return $origins;
	}

	/**
	 * @param list<VariableEffect> $captured the captures of the variable by reference, which define it
	 * @return Origins
	 */
	private static function origins(ControlFlow $flow, ReachingWrites $writes, Node $at, array $captured): array
	{
		$origins = [
			'unset' => !self::passedReaches($writes) && $writes->getUndefined() !== Tier::NEVER,
			'defined' => false,
			'byName' => false,
			'arguments' => [],
			'includes' => [],
		];
		foreach ($writes->getEffects() as $write) {
			$variable = $write->getVariable();
			$node = $write->getPoint()->getNode();
			if ($write->getTier() === Tier::NEVER) {
				continue;
			}

			if ($node instanceof Expr\Include_ && $write->getName() === null) {
				$origins['includes'][] = $node->getStartFilePos();
			} elseif ($write->getName() === null) {
				$origins['byName'] = true;
			} elseif ($variable !== null && $write->getReason()->is(Reason::BY_REFERENCE)) {
				$origins['arguments'][] = $variable->getStartFilePos();
			} elseif (self::defines($write)) {
				$origins['defined'] = true;
			}
		}

		foreach ($writes->getPartial() !== [] ? $captured : [] as $capture) {
			if ($flow->ranBefore($capture->getPoint(), $at) !== Tier::NEVER) {
				$origins['defined'] = true;
			}
		}

		return $origins;
	}

	/**
	 * Whether the write of a named variable leaves it defined: writing its property does not, nor does unset().
	 */
	private static function defines(VariableEffect $write): bool
	{
		$steps = $write->getPlace() !== null ? $write->getPlace()->getSteps() : [];

		return $write->getKind() !== VariableEffect::UNSET
			&& (
				$steps === []
				|| $steps[0]->getKind() === PlaceStep::OFFSET
				|| $steps[0]->getKind() === PlaceStep::APPEND
			);
	}

	/**
	 * @return array<string, true>
	 */
	private static function definedNames(VariableEffects $effects): array
	{
		$names = [];
		foreach ($effects->effects() as $effect) {
			$name = $effect->getName();
			$kind = $effect->getKind();
			if (
				$name !== null
				&& $effect->getTier() !== Tier::NEVER
				&& ($kind === VariableEffect::EXPOSED || in_array($kind, self::WriteKinds, true))
				&& !$effect->getReason()->is(Reason::BY_REFERENCE)
				&& self::defines($effect)
			) {
				$names[$name] = true;
			}
		}

		return $names;
	}

	/**
	 * @return array<string, list<VariableEffect>> the effects of a closure's `use (&$x)`, per variable
	 */
	private static function capturedByReference(VariableEffects $effects): array
	{
		$captured = [];
		foreach ($effects->effects() as $effect) {
			if ($effect->getName() !== null && $effect->getReason()->is(Reason::CLOSURE_USE, 'byReference')) {
				$captured[$effect->getName()][] = $effect;
			}
		}

		return $captured;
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
	 * The names of the top level's doc tags the value on entry reaches.
	 *
	 * @param list<FilePart> $parts
	 * @return array<string, true>
	 */
	private static function taggedFromEntry(ControlFlow $flow, array $parts): array
	{
		$names = [];
		foreach ($parts as $part) {
			foreach ($part->annotations as $annotation) {
				$name = $annotation->getName();
				$node = $annotation->getPoint()->getNode();
				if (
					$name !== null
					&& (!$flow->knows($node) || self::entryReaches($flow->reachingWrites($node, $name)))
				) {
					$names[$name] = true;
				}
			}
		}

		return $names;
	}

	/**
	 * Where the top level gives its includer the variables: its end and its returns.
	 *
	 * @return list<StoppingPoint>
	 */
	private static function ends(ControlFlow $flow): array
	{
		$ends = [];
		foreach ($flow->stoppingPoints() as $stop) {
			if (
				($stop->getKind() === StoppingPoint::END || $stop->getKind() === StoppingPoint::RETURN)
				&& $stop->getRuns() !== Tier::NEVER
			) {
				$ends[] = $stop;
			}
		}

		return $ends;
	}

	/**
	 * Whether the value on entry may be the variable's value at one of the ends.
	 *
	 * @param list<StoppingPoint> $ends
	 */
	private static function reachesAnEnd(ControlFlow $flow, array $ends, string $name): bool
	{
		foreach ($ends as $end) {
			if (self::entryReaches($flow->reachingWritesAtStop($end, $name))) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param array<string, true> $names
	 * @param array<string, list<VariableEffect>> $captured
	 * @return array{array<int, array<string, true>>, array<int, array<string, Origins>>} `ReadVariables::$assignedBefore`
	 *     and `$includeOrigins`
	 */
	private static function beforeIncludes(
		VariableEffects $effects,
		ControlFlow $flow,
		array $names,
		array $captured
	): array
	{
		$assigned = [];
		$origins = [];
		foreach ($effects->effects() as $effect) {
			$include = $effect->getPoint()->getNode();
			if (!$include instanceof Expr\Include_ || isset($assigned[$include->getStartFilePos()])) {
				continue;
			}

			$before = [];
			$others = self::origins($flow, $flow->reachingWrites($include, ''), $include, []);
			$ofNames = ['' => $others];
			foreach (ScopeVariables::names($names) as $name) {
				$writes = $flow->reachingWrites($include, $name);
				if (!self::entryReaches($writes)) {
					$before[$name] = true;
				}

				$ofName = self::origins($flow, $writes, $include, $captured[$name] ?? []);
				if ($ofName !== $others) {
					$ofNames[$name] = $ofName;
				}
			}

			$assigned[$include->getStartFilePos()] = $before;
			$origins[$include->getStartFilePos()] = $ofNames;
		}

		return [$assigned, $origins];
	}

	/**
	 * Whether the value on entry may matter where the writes reach: it may be the value, a reference may change it, or
	 * the variable may be undefined there (unset), where PHPStan reports a read only of a variable defined on entry.
	 */
	private static function entryReaches(ReachingWrites $writes): bool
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

	/**
	 * The names a statement's assignment assigns, binds or updates: what its target writes, not the offsets it reads
	 * nor what a closure in it mentions.
	 *
	 * @return array<string, true>|null
	 */
	public static function assignedAsHeaderPlacement(Stmt $stmt): ?array
	{
		if (
			!$stmt instanceof Stmt\Expression
			|| (
				!$stmt->expr instanceof Expr\Assign
				&& !$stmt->expr instanceof Expr\AssignRef
				&& !$stmt->expr instanceof Expr\AssignOp
			)
		) {
			return null;
		}

		$effects = VariableEffects::of(new Stmt\Function_(new Identifier('{statement}'), ['stmts' => [$stmt]]));
		$written = [];
		foreach ($effects->effects() as $effect) {
			$variable = $effect->getVariable();
			if (
				$variable !== null
				&& is_string($variable->name)
				&& in_array($effect->getKind(), self::WriteKinds, true)
				&& self::covers($stmt->expr->var, $variable)
			) {
				$written[spl_object_id($variable)] = [$variable->getStartFilePos(), $variable->name];
			}
		}

		usort($written, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
		$names = [];
		foreach ($written as [, $name]) {
			$names[$name] = true;
		}

		return $names;
	}

	/**
	 * @param list<VariableEffect> $list
	 * @param list<Call> $calls
	 * @param list<array{int, array{int, int}, int, int, int, string|null, int}> $ops
	 */
	private static function writeOps(array $list, array $calls, int $index, array &$ops): void
	{
		foreach ($calls as $call) {
			$node = $call->getNode();
			if (self::isWritingCall($node, $list)) {
				$ops[] = [$index, self::at($node), 0, count($ops), self::AllOp, null, 0];
			} elseif ($node instanceof Expr\FuncCall) {
				foreach (self::calledByName($node, $list) as $effect) {
					if ($effect->getKind() === VariableEffect::MAY_WRITE && $effect->getName() === null) {
						$ops[] = [$index, self::at($node), 0, count($ops), self::AllOp, null, 0];

						break;
					}
				}
			}
		}

		foreach ($list as $effect) {
			$variable = $effect->getVariable();
			$kind = $effect->getKind();
			if (
				$variable === null
				|| !$effect->getReason()->is(Reason::LIST)
				|| ($kind !== VariableEffect::WRITE && $kind !== VariableEffect::WRITE_THROUGH && $kind !== VariableEffect::BIND)
			) {
				continue;
			}

			$ops[] = [
				$index,
				self::at($effect->getPoint()->getNode()),
				0,
				$variable->getStartFilePos(),
				self::NamesOp,
				is_string($variable->name) ? $variable->name : null,
				$variable->getStartLine(),
			];
		}

		foreach ($list as $effect) {
			$order = count($ops);
			$reason = $effect->getReason();
			$kind = $effect->getKind();
			$variable = $effect->getVariable();
			$at = $effect->getPoint()->getNode();
			$direct = $kind !== VariableEffect::WRITE_THROUGH;
			$sub = 0;
			$place = null;
			$op = self::NamesOp;
			$position = self::at($at);
			if (self::isWritingCall($at, $list)) {
				continue;
			}

			if ($reason->is(Reason::LIST) || $variable === null) {
				if ($reason->is(Reason::INCLUDE)) {
					$ops[] = [$index, $position, 0, $order, self::IncludeOp, null, $at->getStartLine()];
				} elseif ($reason->is(Reason::EVAL)) {
					$ops[] = [$index, $position, 0, $order, self::AllOp, null, 0];
				}

				continue;
			}

			if (
				$reason->is(Reason::ASSIGN)
				|| $reason->is(Reason::ASSIGN_OPERATOR)
				|| $reason->is(Reason::INCREMENT)
				|| $reason->is(Reason::REFERENCE)
			) {
				if ($kind === VariableEffect::GUARDED_READ || $kind === VariableEffect::READ) {
					continue;
				}

				$place = $direct ? $variable : self::targetOf($at);
			} elseif ($reason->is(Reason::REFERENCED, 'assign')) {
				$sub = 1;
				$place = $direct ? $variable : ($at instanceof Expr\AssignRef ? $at->expr : null);
			} elseif ($reason->is(Reason::REFERENCED, 'arrayItem')) {
				$item = $at instanceof Expr\Array_ ? self::itemOf($at, $variable) : null;
				if ($item === null) {
					continue; // @codeCoverageIgnore the point holds the item
				}

				$position = self::at($item);
				$place = $item->value;
			} elseif ($reason->is(Reason::UNSET)) {
				$place = $at instanceof Stmt\Unset_ ? self::coveringOf($at->vars, $variable) : null;
				if ($kind === VariableEffect::UNSET && is_string($variable->name)) {
					$ops[] = [$index, $position, 0, $order, self::UnsetOp, $variable->name, 0];
					$order++;
				}
			} elseif ($reason->is(Reason::FOREACH)) {
				if (!$at instanceof Stmt\Foreach_) {
					continue; // @codeCoverageIgnore the point is the foreach
				}

				$sub = $reason->getDetail() === 'key' ? 1 : 0;
				$place = $direct ? $variable : ($sub === 1 ? $at->keyVar : $at->valueVar);
			} elseif (
				$reason->is(Reason::CATCH)
				|| ($kind === VariableEffect::EXPOSED && ($reason->is(Reason::STATIC) || $reason->is(Reason::GLOBAL)))
				|| $reason->is(Reason::CLOSURE_USE, 'byReference')
			) {
				$place = $variable;
			} elseif (
				$reason->is(Reason::BY_REFERENCE)
				&& ($kind === VariableEffect::MAY_WRITE || $kind === VariableEffect::WRITE_THROUGH)
				&& $at instanceof Expr\CallLike
			) {
				$op = self::ArgumentOp;
				$place = $direct ? $variable : self::coveringOf(self::argumentValues($at), $variable);
			}

			if ($place === null) {
				continue;
			}

			$name = self::recordedName(Place::of($place));
			$ops[] = [$index, $position, $sub, $order, $op, $name, $variable->getStartLine()];
		}
	}

	/**
	 * A call that may write every variable: by its name, PHP's global function (`extract()`, `\extract()`, unqualified in
	 * a namespace); a qualified `Foo\extract()` is a user function; `parse_str()` of one argument only below PHP 8.0.
	 *
	 * @param list<VariableEffect> $list
	 */
	private static function isWritingCall(Node $at, array $list): bool
	{
		if (!$at instanceof Expr\FuncCall || !$at->name instanceof Node\Name || $at->isFirstClassCallable()) {
			return false;
		}

		$function = $at->name->toLowerString();

		return $function === 'extract'
			|| (
				($function === 'parse_str' || $function === 'mb_parse_str')
				&& count($at->getArgs()) < 2
				&& self::reachesTheScope($at, $list)
			);
	}

	/**
	 * Whether the call reaches the variables by name at the analysed PHP version, as the core's effect on every variable
	 * at the call says (`parse_str()` of one argument and `assert()` of code: an error from PHP 8.0); without one, it does.
	 *
	 * @param list<VariableEffect> $list
	 */
	private static function reachesTheScope(Expr\FuncCall $call, array $list): bool
	{
		foreach ($list as $effect) {
			if (
				$effect->getVariable() === null
				&& $effect->getName() === null
				&& $effect->getPoint()->getNode() === $call
				&& ($effect->getKind() === VariableEffect::MAY_WRITE || $effect->getKind() === VariableEffect::READ)
			) {
				return $effect->getTier() !== Tier::NEVER;
			}
		}

		return true; // @codeCoverageIgnore the call has a scope effect
	}

	/**
	 * The name a write of a place records.
	 *
	 * @return string|null its root's, a literal string key's of `$GLOBALS`; null for every variable
	 */
	private static function recordedName(Place $place): ?string
	{
		$first = $place->getSteps()[0] ?? null;
		if (
			$place->getRootName() === 'GLOBALS'
			&& $first !== null
			&& ($first->getKind() === PlaceStep::OFFSET || $first->getKind() === PlaceStep::APPEND)
		) {
			$key = $first->getKey();

			return is_string($key) && !$first->isDynamic() ? $key : null;
		}

		return $place->getRootName();
	}

	private static function targetOf(Node $at): ?Expr
	{
		if (
			$at instanceof Expr\Assign
			|| $at instanceof Expr\AssignOp
			|| $at instanceof Expr\AssignRef
			|| $at instanceof Expr\PreInc
			|| $at instanceof Expr\PreDec
			|| $at instanceof Expr\PostInc
			|| $at instanceof Expr\PostDec
		) {
			return $at->var;
		}

		return null; // @codeCoverageIgnore the point is the write
	}

	private static function itemOf(Expr\Array_ $array, Expr\Variable $variable): ?Node\ArrayItem
	{
		foreach ($array->items as $item) {
			if ($item->byRef && self::covers($item->value, $variable)) {
				return $item;
			}
		}

		return null; // @codeCoverageIgnore the point holds the item
	}

	/**
	 * @return list<Expr>
	 */
	private static function argumentValues(Expr\CallLike $call): array
	{
		$values = [];
		foreach ($call->getRawArgs() as $arg) {
			if ($arg instanceof Node\Arg) {
				$values[] = $arg->value;
			}
		}

		return $values;
	}

	/**
	 * @param array<Expr> $places
	 */
	private static function coveringOf(array $places, Expr\Variable $variable): ?Expr
	{
		foreach ($places as $place) {
			if (self::covers($place, $variable)) {
				return $place;
			}
		}

		return null; // @codeCoverageIgnore the point holds the variable
	}

	private static function covers(Node $outer, Node $inner): bool
	{
		return $outer->getStartFilePos() <= $inner->getStartFilePos()
			&& $inner->getEndFilePos() <= $outer->getEndFilePos();
	}

	/**
	 * Whether the effect assigns its variable: the target of an assignment, a destructuring, `foreach`, `catch` or a
	 * reference, `static` or `global`.
	 */
	public static function isTarget(VariableEffect $effect): bool
	{
		$kind = $effect->getKind();
		$reason = $effect->getReason();

		return ($kind === VariableEffect::WRITE && ($reason->is(Reason::ASSIGN) || $reason->is(Reason::CATCH)))
			|| (
				($kind === VariableEffect::WRITE || $kind === VariableEffect::BIND)
				&& ($reason->is(Reason::LIST) || $reason->is(Reason::FOREACH))
			)
			|| ($kind === VariableEffect::BIND && $reason->is(Reason::REFERENCE))
			|| ($kind === VariableEffect::EXPOSED && ($reason->is(Reason::STATIC) || $reason->is(Reason::GLOBAL)));
	}

	/**
	 * @param list<VariableEffect> $list
	 * @param list<Call> $calls
	 * @param array<string, true> $parameters
	 * @param list<array{int, array{int, int}, int, int, string, int}> $ops
	 */
	private static function readOps(
		array $list,
		array $calls,
		array $parameters,
		int $index,
		array &$ops,
		ReadVariables $read
	): void
	{
		foreach ($calls as $call) {
			$node = $call->getNode();
			if ($node instanceof Expr\FuncCall && $node->name instanceof Node\Name) {
				self::callReads($node, $node->name, $list, $index, $ops, $read);
			}
		}

		$byVariable = [];
		foreach ($list as $effect) {
			$reason = $effect->getReason();
			$variable = $effect->getVariable();
			$at = $effect->getPoint()->getNode();

			if ($reason->is(Reason::ARROW_FUNCTION)) {
				continue;
			}

			if ($reason->is(Reason::CLOSURE_USE)) {
				$name = $effect->getName();
				if ($name !== null && $effect->getKind() === VariableEffect::EXPOSED) {
					$ops[] = [$index, self::at($at), 1, count($ops), $name, self::Names | self::Values];
				}

				continue;
			}

			if ($variable === null) {
				if ($reason->is(Reason::EVAL)) {
					$read->all = true;
					self::readsAny($read, $at, 'eval');
				}

				continue;
			}

			$id = spl_object_id($variable);
			$byVariable[$id] = [$variable, ($byVariable[$id][1] ?? false) || self::isWritten($effect)];
		}

		foreach ($byVariable as [$variable, $written]) {
			if (!is_string($variable->name)) {
				$read->all = true;
				self::readsAny($read, $variable, self::VariableVariable);

				continue;
			}

			if ($variable->name === 'GLOBALS') {
				$read->all = true;

				continue;
			}

			$ops[] = [
				$index,
				self::at($variable),
				1,
				0,
				$variable->name,
				$written || isset($parameters[$variable->name]) ? self::Names : self::Names | self::Values,
			];
		}

		self::globalsKeyReads($list, $index, $ops, $read);
	}

	private static function readsAny(ReadVariables $read, Node $at, string $what): void
	{
		$read->dynamicReads[$at->getStartFilePos()] = [$what, $at->getStartLine()];
	}

	/**
	 * What a call of PHP's global function reads, by its name: `compact()` its literal names, a function reading by name
	 * everything, `call_user_func()` of a scope function's literal name what the core gives the function it calls.
	 *
	 * @param list<VariableEffect> $list
	 * @param list<array{int, array{int, int}, int, int, string, int}> $ops
	 */
	private static function callReads(
		Expr\FuncCall $call,
		Node\Name $name,
		array $list,
		int $index,
		array &$ops,
		ReadVariables $read
	): void
	{
		$function = $name->toLowerString();
		if ($function === 'compact') {
			[$names, $any] = self::compactedNames($call, $list);
			if ($any) {
				$read->all = true;
				self::readsAny($read, $call, $function . '()');
			}

			foreach ($names as $compacted) {
				$ops[] = [$index, self::at($call), 1, count($ops), $compacted, self::Names | self::Values];
			}

			return;
		}

		if ($function === 'call_user_func' || $function === 'call_user_func_array') {
			foreach (self::calledByName($call, $list) as $effect) {
				$called = $effect->getName();
				if ($called === null) {
					$read->all = true;
					self::readsAny($read, $call, $function . '()');
				} elseif ($effect->getKind() === VariableEffect::READ) {
					$ops[] = [$index, self::at($call), 1, count($ops), $called, self::Names | self::Values];
				}
			}

			return;
		}

		if (
			self::readsByName($function, $call->args)
			&& (!in_array($function, ['parse_str', 'mb_parse_str', 'assert'], true) || self::reachesTheScope(
				$call,
				$list,
			))
		) {
			$read->all = true;
			self::readsAny($read, $call, $function . '()');
		}
	}

	/**
	 * The effects the core gives a scope function called by `call_user_func()` or `call_user_func_array()` of its literal
	 * name, where PHP runs it in the caller's scope at the analysed version.
	 *
	 * @param list<VariableEffect> $list
	 * @return list<VariableEffect>
	 */
	private static function calledByName(Expr\FuncCall $call, array $list): array
	{
		$effects = [];
		foreach ($list as $effect) {
			if (
				$effect->getPoint()->getNode() === $call
				&& $effect->getReason()->is(Reason::CALL_USER_FUNC)
				&& $effect->getTier() !== Tier::NEVER
			) {
				$effects[] = $effect;
			}
		}

		return $effects;
	}

	/**
	 * @param array<Node> $args
	 */
	private static function readsByName(string $function, array $args): bool
	{
		if ($function === 'extract' || $function === 'get_defined_vars') {
			return true;
		}

		if ($function === 'parse_str' || $function === 'mb_parse_str') {
			return count($args) < 2;
		}

		$first = $args[0] ?? null;

		return $function === 'assert'
			&& $first instanceof Node\Arg
			&& (
				$first->value instanceof String_
				|| $first->value instanceof Node\Scalar\InterpolatedString
				|| $first->value instanceof Expr\BinaryOp\Concat
			);
	}

	/**
	 * The names compact() reads in source order, as the core's effects at the call give them.
	 *
	 * @param list<VariableEffect> $list
	 * @return array{list<string>, bool} the names, and whether it may read any other
	 */
	private static function compactedNames(Expr\FuncCall $call, array $list): array
	{
		$names = [];
		$any = false;
		foreach ($list as $effect) {
			if ($effect->getPoint()->getNode() !== $call || $effect->getKind() !== VariableEffect::READ) {
				continue;
			}

			$name = $effect->getName();
			if ($name === null) {
				$any = $any || $effect->getTier() !== Tier::NEVER;
			} else {
				$names[] = $name;
			}
		}

		return [$names, $any];
	}

	/**
	 * @param list<VariableEffect> $annotations
	 * @param list<array{int, array{int, int}, int, int, string, int}> $ops
	 */
	private static function annotationOps(array $annotations, int $index, array &$ops, int $flags = 0): void
	{
		foreach ($annotations as $annotation) {
			$name = $annotation->getName();
			if ($name !== null) {
				$at = self::at($annotation->getPoint()->getNode());
				$ops[] = [$index, $at, 0, count($ops), $name, self::Names | $flags];
			}
		}
	}

	/**
	 * An arrow function reads as the top level does (its parameters and those of the arrow functions around it are no
	 * values); a function, a method or a closure only through `global` and `$GLOBALS`, at any depth.
	 *
	 * @param array<string, true> $outer
	 * @param list<array{int, array{int, int}, int, int, string, int}> $ops
	 */
	private static function declaredReads(
		Declaration $declaration,
		array $outer,
		int $index,
		array &$ops,
		ReadVariables $read
	): void
	{
		$body = $declaration->effects();
		if ($declaration->getKind() !== Declaration::ARROW_FUNCTION) {
			self::globalReads($body, $index, $ops, $read);

			return;
		}

		$parameters = $outer;
		foreach ($body->effects() as $effect) {
			$name = $effect->getName();
			if ($name !== null && $effect->getReason()->is(Reason::PARAMETER)) {
				$parameters[$name] = true;
			}
		}

		self::readOps($body->effects(), $body->calls(), $parameters, $index, $ops, $read);
		self::annotationOps($body->annotations(), $index, $ops, self::Unordered);
		foreach ($body->declarations() as $inner) {
			self::declaredReads($inner, $parameters, $index, $ops, $read);
		}
	}

	/**
	 * The values of the top level a function-like reads by `global $x` and `$GLOBALS['x']` (not where it only assigns
	 * `$GLOBALS['x'] = …`), everything by `global $$x` or `$GLOBALS` otherwise, itself and the function-likes inside.
	 *
	 * @param list<array{int, array{int, int}, int, int, string, int}> $ops
	 */
	private static function globalReads(VariableEffects $body, int $index, array &$ops, ReadVariables $read): void
	{
		$list = $body->effects();
		foreach ($list as $effect) {
			if ($effect->getKind() !== VariableEffect::EXPOSED || !$effect->getReason()->is(Reason::GLOBAL)) {
				continue;
			}

			$name = $effect->getName();
			$at = $effect->getVariable() ?? $effect->getPoint()->getNode();
			if ($name === null) {
				self::readsAny($read, $at, self::VariableVariable);
			} else {
				$ops[] = [$index, self::at($at), 1, count($ops), $name, self::Values | self::Unordered];
			}
		}

		self::globalsKeyReads($list, $index, $ops, $read);
		foreach ($body->declarations() as $declaration) {
			self::globalReads($declaration->effects(), $index, $ops, $read);
		}
	}

	/**
	 * The globals read by a literal key of `$GLOBALS` (not where it only assigns `$GLOBALS['x'] = …`), any by another.
	 *
	 * @param list<VariableEffect> $list
	 * @param list<array{int, array{int, int}, int, int, string, int}> $ops
	 */
	private static function globalsKeyReads(array $list, int $index, array &$ops, ReadVariables $read): void
	{
		$globals = [];
		foreach ($list as $effect) {
			$variable = $effect->getVariable();
			$reason = $effect->getReason();
			if ($variable === null || $effect->getName() !== 'GLOBALS' || $reason->is(Reason::ARROW_FUNCTION)) {
				continue;
			}

			$steps = $effect->getPlace() !== null ? $effect->getPlace()->getSteps() : [];
			$first = $steps[0] ?? null;
			$key = $first !== null && $first->getKind() === PlaceStep::OFFSET ? $first->getKey() : null;
			$assigned = $effect->getKind() === VariableEffect::WRITE_THROUGH
				&& $reason->is(Reason::ASSIGN)
				&& count($steps) === 1;
			$id = spl_object_id($variable);
			$globals[$id] = [
				$variable,
				$first,
				is_string($key) && !$first->isDynamic() ? $key : null,
				($globals[$id][3] ?? false) || $assigned,
			];
		}

		foreach ($globals as [$variable, $first, $key, $assigned]) {
			if ($key === null || $first === null) {
				self::readsAny($read, $variable, '$GLOBALS');
			} elseif (!$assigned) {
				$ops[] = [$index, self::at($first->getNode()), 1, count($ops), $key, self::Values | self::Unordered];
			}
		}
	}

	/**
	 * @return array{array<string, true>, array<int, array{string, int}>} `ReadVariables::$globals` and `$dynamicGlobals`
	 */
	private static function globalsReadInAFunction(VariableEffects $effects): array
	{
		$ops = [];
		$read = new ReadVariables();
		self::globalReads($effects, 0, $ops, $read);
		$names = [];
		foreach ($ops as [, , , , $name]) {
			$names[$name] = true;
		}

		return [$names, $read->dynamicReads];
	}

	private static function isWritten(VariableEffect $effect): bool
	{
		return self::isTarget($effect)
			|| $effect->getKind() === VariableEffect::UNSET
			|| $effect->getReason()->is(Reason::PARAMETER);
	}

	/**
	 * Where a node is in source order: by its start, an enclosing node first.
	 *
	 * @return array{int, int}
	 */
	private static function at(Node $node): array
	{
		return [$node->getStartFilePos(), -$node->getEndFilePos()];
	}

	/**
	 * @template T of array<mixed>
	 * @param list<T> $ops
	 * @param-out list<T> $ops
	 */
	private static function sort(array &$ops): void
	{
		usort(
			$ops,
			static fn (array $a, array $b): int => [$a[0], $a[1], $a[2], $a[3]] <=> [$b[0], $b[1], $b[2], $b[3]],
		);
	}

}
