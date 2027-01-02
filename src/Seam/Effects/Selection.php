<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Seam\Effects;

use OriPhpstan\Spaghetti\Summary\ScopeVariables;
use OriPhpstan\Spaghetti\Typing\ReadNames;
use OriPhpstan\Trace\Facts\Call;
use OriPhpstan\Trace\Facts\Declaration;
use OriPhpstan\Trace\Facts\Place;
use OriPhpstan\Trace\Facts\PlaceStep;
use OriPhpstan\Trace\Facts\Reason;
use OriPhpstan\Trace\Facts\Tier;
use OriPhpstan\Trace\Facts\VariableEffect;
use OriPhpstan\Trace\Facts\VariableEffects;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;
use function array_diff_key;
use function array_fill_keys;
use function array_keys;
use function array_slice;
use function count;
use function in_array;
use function is_string;
use function ltrim;
use function spl_object_id;
use function strtolower;
use function usort;

/**
 * This package's read and write sets of a file's top level, as named selections over the tracing core's variable
 * effects.
 *
 * @phpstan-import-type ByName from ReadVariables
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
	 * @param bool $runsStrings whether `assert()` runs a string as code, as below PHP 8.0
	 */
	public static function readAsPerFileFacts(VariableEffects $effects, array $parts, bool $runsStrings): ReadVariables
	{
		$read = new ReadVariables();
		$ops = [];
		foreach ($parts as $index => $part) {
			if ($part->stmt !== null) {
				self::readOps($effects->effectsIn([$part->stmt]), $part->calls, null, $index, $ops, $read);
			}

			self::annotationOps($part->annotations, $index, $ops);
			foreach ($part->declarations as $declaration) {
				self::declaredReads($declaration, [], $index, $ops, $read);
			}
		}

		$inFunction = self::globalsReadInAFunction($effects);
		$read->globals = array_fill_keys(array_keys($inFunction->values), true);
		$read->dynamicGlobals = $inFunction->dynamicReads;
		$read->nameExpressions += $inFunction->nameExpressions;
		if ($runsStrings) {
			self::assertedReads($effects, false, $read);
		}

		self::sort($ops);
		foreach ($ops as [, , , , $name, $kind]) {
			if (($kind & self::Names) !== 0) {
				$read->names[$name] = true;
			}
		}

		$read->defined = self::definedNames($effects);
		$own = [];
		$flow = $effects->flow();
		$entry = $flow->isOpen() ? null : EntryReaches::of($effects, $flow, $parts, $read);
		foreach ($ops as [, , , , $name, $kind]) {
			$unordered = ($kind & self::Unordered) !== 0 || $entry === null;
			if (($kind & self::Values) !== 0) {
				if ($unordered || isset($entry->reads[$name])) {
					$read->values[$name] = true;
					$own += ($kind & self::Unordered) === 0 ? [$name => true] : [];
				}

				if (($kind & self::Unordered) === 0 && ($entry === null || isset($entry->readsPassed[$name]))) {
					$read->readFirst[$name] = true;
				}
			}

			if (($kind & self::Names) !== 0 && ($unordered || isset($entry->forwards[$name]))) {
				$read->forwarded[$name] = true;
			}
		}

		$read->onlyGlobals = array_diff_key($read->values, $own);

		return $read;
	}

	/**
	 * Whether the write of a named variable leaves it defined: writing its property does not, nor does unset().
	 */
	public static function defines(VariableEffect $write): bool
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
	 * The names an assignment, `foreach`, `static` or `global` statement assigns, binds or updates: what its targets
	 * write, not the offsets they read nor what a closure or the body of the loop mentions.
	 *
	 * @return array<string, true>
	 */
	public static function writtenAsHeaderPlacement(Stmt $stmt): array
	{
		$targets = [];
		if (
			$stmt instanceof Stmt\Expression
			&& (
				$stmt->expr instanceof Expr\Assign
				|| $stmt->expr instanceof Expr\AssignRef
				|| $stmt->expr instanceof Expr\AssignOp
			)
		) {
			$targets[] = $stmt->expr->var;
		} elseif ($stmt instanceof Stmt\Foreach_) {
			$targets[] = $stmt->valueVar;
			if ($stmt->keyVar !== null) {
				$targets[] = $stmt->keyVar;
			}

			$stmt = new Stmt\Foreach_(
				$stmt->expr,
				$stmt->valueVar,
				['keyVar' => $stmt->keyVar, 'byRef' => $stmt->byRef],
				$stmt->getAttributes(),
			);
		} elseif ($stmt instanceof Stmt\Global_) {
			$targets = $stmt->vars;
		} elseif ($stmt instanceof Stmt\Static_) {
			foreach ($stmt->vars as $static) {
				$targets[] = $static->var;
			}
		}

		if ($targets === []) {
			return [];
		}

		$effects = VariableEffects::of(new Stmt\Function_(new Identifier('{statement}'), ['stmts' => [$stmt]]));
		$written = [];
		foreach ($effects->effects() as $effect) {
			$variable = $effect->getVariable();
			if (
				$variable !== null
				&& is_string($variable->name)
				&& (in_array($effect->getKind(), self::WriteKinds, true) || self::isTarget($effect))
				&& self::coveringOf($targets, $variable) !== null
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
		if (!$at instanceof Expr\FuncCall || !$at->name instanceof Node\Name || $at->isPartialFunctionApplication()) {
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

		return null;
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
	 * @param array<string, true>|null $parameters of the arrow functions around it, null outside one
	 * @param list<array{int, array{int, int}, int, int, string, int}> $ops
	 */
	private static function readOps(
		array $list,
		array $calls,
		?array $parameters,
		int $index,
		array &$ops,
		ReadVariables $read
	): void
	{
		foreach ($calls as $call) {
			$node = $call->getNode();
			if ($node instanceof Expr\FuncCall && $node->name instanceof Node\Name) {
				self::callReads($node, $node->name, $list, $parameters !== null, $index, $ops, $read);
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
					$read->dynamicReads[$at->getStartFilePos()] = self::byName('eval', [], $parameters !== null);
				}

				continue;
			}

			$id = spl_object_id($variable);
			$byVariable[$id] = [$variable, ($byVariable[$id][1] ?? false) || self::isWritten($effect)];
		}

		foreach ($byVariable as [$variable, $written]) {
			if (!is_string($variable->name)) {
				$read->all = true;
				if (!$written && $parameters === null) {
					$read->dynamicReads[$variable->getStartFilePos()] = self::byName(
						self::VariableVariable,
						[self::nameOf($read, $variable->name, ReadNames::Name)],
					);
				}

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

	/**
	 * @param list<string> $keys
	 * @param list<string>|null $of
	 * @return ByName
	 */
	private static function byName(
		string $what,
		array $keys = [],
		bool $global = false,
		?array $of = null,
		bool $arrays = false
	): array
	{
		return [
			'what' => $what,
			'keys' => $keys,
			'of' => $of,
			'arrays' => $arrays,
			'global' => $global,
			'assigned' => [],
		];
	}

	/**
	 * A key of the expression giving the names, and its kind for the walk.
	 *
	 * @param ReadNames::* $kind
	 */
	private static function nameOf(ReadVariables $read, Expr $names, string $kind): string
	{
		$key = ReadNames::key($names);
		$read->nameExpressions[$key] = $kind;

		return $key;
	}

	/**
	 * What a call of PHP's global function reads, by its name: `compact()` its literal names, a function reading by name
	 * what it is given, `call_user_func()` of a scope function's literal name what the core gives the function it calls.
	 *
	 * @param list<VariableEffect> $list
	 * @param bool $arrow whether it stands in an arrow function, whose scope has none of the variables around it by name
	 * @param list<array{int, array{int, int}, int, int, string, int}> $ops
	 */
	private static function callReads(
		Expr\FuncCall $call,
		Node\Name $name,
		array $list,
		bool $arrow,
		int $index,
		array &$ops,
		ReadVariables $read
	): void
	{
		if ($call->isPartialFunctionApplication()) {
			return;
		}

		$function = $name->toLowerString();
		if ($function === 'compact') {
			[$names, $any] = self::compactedNames($call, $list);
			if ($any) {
				$read->all = true;
				if (!$arrow) {
					$read->dynamicReads[$call->getStartFilePos()] = self::byName(
						$function . '()',
						self::compactedKeys($read, $call->getArgs()),
					);
				}
			}

			foreach ($names as $compacted) {
				$ops[] = [$index, self::at($call), 1, count(
					$ops,
				), $compacted, $arrow ? self::Names : self::Names | self::Values];
			}

			return;
		}

		if ($function === 'call_user_func' || $function === 'call_user_func_array') {
			foreach (self::calledByName($call, $list) as $effect) {
				$called = $effect->getName();
				if ($called !== null) {
					if ($effect->getKind() === VariableEffect::READ) {
						$flags = $arrow ? self::Names : self::Names | self::Values;
						$ops[] = [$index, self::at($call), 1, count($ops), $called, $flags];
					}

					continue;
				}

				$read->all = true;
				$use = $arrow ? null : self::calledRead($read, $call, $function);
				if ($use !== null) {
					$read->dynamicReads[$call->getStartFilePos()] = $use;
				}
			}

			return;
		}

		if (!self::readsByName($function, $call->args)) {
			return;
		}

		$parses = $function === 'parse_str' || $function === 'mb_parse_str';
		if (($parses || $function === 'assert') && !self::reachesTheScope($call, $list)) {
			return;
		}

		$read->all = true;
		if ($function === 'assert') {
			$read->dynamicReads[$call->getStartFilePos()] = self::byName('assert()', [], $arrow);
		} elseif (!$arrow && ($function !== 'extract' || !self::overwritesOnly($call->getArgs()))) {
			$read->dynamicReads[$call->getStartFilePos()] = self::byName(
				$function . '()',
				$function === 'get_defined_vars'
					? []
					: [self::nameOf($read, $call, $parses ? ReadNames::Parsed : ReadNames::Extracted)],
				false,
				null,
				$parses,
			);
		}
	}

	/**
	 * What a scope function called by `call_user_func()` of its literal name reads by name.
	 *
	 * @return ByName|null null where it only writes
	 */
	private static function calledRead(ReadVariables $read, Expr\FuncCall $call, string $function): ?array
	{
		$args = $call->getArgs();
		$called = $args[0]->value ?? null;
		$name = $called instanceof String_ ? strtolower(ltrim($called->value, '\\')) : null;
		$rest = array_slice($args, 1);
		if ($name === 'extract' && $function === 'call_user_func' && self::overwritesOnly($rest)) {
			return null;
		}

		return self::byName(
			$function . '()',
			$name === 'compact' ? self::compactedKeys($read, $rest) : [],
			false,
			null,
			$name === 'parse_str' || $name === 'mb_parse_str',
		);
	}

	/**
	 * The `assert()` of an expression that may be a string, which may read any variable of its scope.
	 *
	 * @param bool $inFunction whether the body is a function's or an arrow function's, where such code reaches the globals
	 */
	private static function assertedReads(VariableEffects $body, bool $inFunction, ReadVariables $read): void
	{
		foreach ($body->calls() as $call) {
			$node = $call->getNode();
			$asserted = $node instanceof Expr\FuncCall
				&& $node->name instanceof Node\Name
				&& $node->name->toLowerString() === 'assert'
				? $node->getRawArgs()[0] ?? null
				: null;
			if (
				!$asserted instanceof Node\Arg
				|| self::isBoolean($asserted->value)
				|| self::readsByName('assert', [$asserted])
			) {
				continue;
			}

			$position = $node->getStartFilePos();
			$use = self::byName('assert()', [self::nameOf($read, $asserted->value, ReadNames::Asserted)], true);
			$read->dynamicGlobals[$position] = $use;
			$use['global'] = $inFunction;
			$read->dynamicReads[$position] = $use;
		}

		foreach ($body->declarations() as $declaration) {
			self::assertedReads($declaration->effects(), true, $read);
		}
	}

	private static function isBoolean(Expr $expr): bool
	{
		return $expr instanceof Expr\Instanceof_
			|| $expr instanceof Expr\BooleanNot
			|| $expr instanceof Expr\Isset_
			|| $expr instanceof Expr\Empty_
			|| ($expr instanceof Expr\BinaryOp && in_array(
				$expr->getOperatorSigil(),
				['&&', '||', 'and', 'or', 'xor', '==', '!=', '===', '!==', '<', '<=', '>', '>='],
				true,
			));
	}

	/**
	 * Whether the arguments of extract() leave its default flags, with which it replaces whatever exists.
	 *
	 * @param array<Node\Arg> $args
	 */
	private static function overwritesOnly(array $args): bool
	{
		return count($args) === 1 && !$args[0]->unpack;
	}

	/**
	 * @param array<Node\Arg> $args
	 * @return list<string>
	 */
	private static function compactedKeys(ReadVariables $read, array $args): array
	{
		$keys = [];
		foreach ($args as $arg) {
			if (!$arg->value instanceof String_) {
				$keys[] = self::nameOf($read, $arg->value, ReadNames::Compacted);
			}
		}

		return $keys;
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
	 * The globals a function-like and those inside it read: by `global`, a key of `$GLOBALS` it does not only write, and
	 * code it evaluates.
	 *
	 * @param list<array{int, array{int, int}, int, int, string, int}> $ops
	 * @param bool $function whether the body is a function's, whose variables only it reads
	 */
	private static function globalReads(
		VariableEffects $body,
		int $index,
		array &$ops,
		ReadVariables $read,
		bool $function = true
	): void
	{
		$list = $body->effects();
		foreach ($body->calls() as $call) {
			$node = $call->getNode();
			if (
				$node instanceof Expr\FuncCall
				&& $node->name instanceof Node\Name
				&& $node->name->toLowerString() === 'assert'
				&& self::readsByName('assert', $node->args)
				&& self::reachesTheScope($node, $list)
			) {
				$read->dynamicReads[$node->getStartFilePos()] = self::byName('assert()', [], true);
			}
		}

		foreach ($list as $effect) {
			if ($effect->getReason()->is(Reason::EVAL)) {
				$node = $effect->getPoint()->getNode();
				$read->dynamicReads[$node->getStartFilePos()] = self::byName('eval', [], true);
			}

			if ($effect->getKind() !== VariableEffect::EXPOSED || !$effect->getReason()->is(Reason::GLOBAL)) {
				continue;
			}

			$name = $effect->getName();
			$at = $effect->getVariable() ?? $effect->getPoint()->getNode();
			if ($name === null) {
				$read->reachesAny = true;
				$read->dynamicReads[$at->getStartFilePos()] = self::byName(
					self::VariableVariable,
					$at instanceof Expr\Variable && $at->name instanceof Expr
						? [self::nameOf($read, $at->name, ReadNames::Name)]
						: [],
					true,
					$function ? self::namesRead($body) : null,
				);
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
	 * The variables of its scope a function's body reads.
	 *
	 * @return list<string>|null null where it may read any
	 */
	private static function namesRead(VariableEffects $body): ?array
	{
		foreach ($body->effects() as $effect) {
			if ($effect->getReason()->is(Reason::INCLUDE)) {
				return null;
			}
		}

		$ops = [];
		$read = new ReadVariables();
		self::readOps($body->effects(), $body->calls(), null, 0, $ops, $read);
		foreach ($body->declarations() as $declaration) {
			if ($declaration->getKind() === Declaration::ARROW_FUNCTION) {
				self::declaredReads($declaration, [], 0, $ops, $read);
			}
		}

		if ($read->dynamicReads !== []) {
			return null;
		}

		$names = [];
		foreach ($ops as [, , , , $name, $kind]) {
			if (($kind & self::Values) !== 0) {
				$names[$name] = true;
			}
		}

		return ScopeVariables::names($names);
	}

	/**
	 * The globals read by a literal key of `$GLOBALS` (not where it only writes it), by name through another.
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
				&& count($steps) === 1
				&& (
					$reason->is(Reason::ASSIGN)
					|| $reason->is(Reason::LIST)
					|| $reason->is(Reason::FOREACH)
					|| $reason->is(Reason::REFERENCE)
					|| $reason->is(Reason::UNSET)
				);
			$id = spl_object_id($variable);
			$globals[$id] = [
				$variable,
				$first,
				$key !== null && !$first->isDynamic() ? (string) $key : null,
				($globals[$id][3] ?? false) || $assigned,
			];
		}

		foreach ($globals as [$variable, $first, $key, $assigned]) {
			if ($key === null || $first === null) {
				$read->reachesAny = true;
			}

			if ($assigned) {
				continue;
			}

			if ($key === null || $first === null) {
				$name = $first !== null ? $first->getDynamic() : null;
				$read->dynamicReads[$variable->getStartFilePos()] = self::byName(
					'$GLOBALS',
					$name !== null ? [self::nameOf($read, $name, ReadNames::Name)] : [],
					true,
				);
			} else {
				$ops[] = [$index, self::at($first->getNode()), 1, count($ops), $key, self::Values | self::Unordered];
			}
		}
	}

	/**
	 * What the file reads of the globals where it runs in a function, as `values`, `dynamicReads` and `nameExpressions`.
	 */
	private static function globalsReadInAFunction(VariableEffects $effects, bool $function = false): ReadVariables
	{
		$ops = [];
		$read = new ReadVariables();
		self::globalReads($effects, 0, $ops, $read, $function);
		foreach ($ops as [, , , , $name]) {
			$read->values[$name] = true;
		}

		return $read;
	}

	/**
	 * What a function's body, and those inside it, read of the globals, as `values` and `dynamicReads`.
	 */
	public static function globalsReadBy(VariableEffects $body): ReadVariables
	{
		return self::globalsReadInAFunction($body, true);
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
