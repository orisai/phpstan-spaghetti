<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Seam\Effects;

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
use function count;
use function in_array;
use function is_string;
use function spl_object_id;
use function usort;

/**
 * This package's historical read and write sets of a file's top level, reproduced as named selections over the tracing
 * core's variable effects, answer for answer (the old visitors run beside them in Unit\Seam\Effects).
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

	/**
	 * W-syn and First of the per-file facts, as `WrittenVariablesVisitor` collected them: the targets of writes, unset()
	 * and bindings (an offset or a property by its root, `$GLOBALS['k']` as `$k`, every variable a destructuring target
	 * mentions, offsets and closures included), every argument of a call (of an argument whose place is an array
	 * literal, every variable the literal mentions), everything for a write by name (a qualified `Foo\extract()` too);
	 * whether a name's first mention in source order is no direct target.
	 *
	 * @param list<FilePart> $parts
	 */
	public static function writtenAsPerFileFacts(VariableEffects $effects, array $parts): WrittenVariables
	{
		$ops = [];
		$mentions = [];
		foreach ($parts as $index => $part) {
			if ($part->stmt === null) {
				continue;
			}

			$list = $effects->effectsIn([$part->stmt]);
			self::writeOps($list, $part->calls, $part->declarations, $index, $ops);
			self::mentions($list, $index, $mentions);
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

		self::sort($mentions);
		foreach ($mentions as [, , , , $name, $read]) {
			$written->firstMentions[$name] ??= $read;
		}

		return $written;
	}

	/**
	 * R-names and R-values of the per-file facts, as `ReadVariablesVisitor` collected them: every name the top level
	 * and its arrow functions mention (`@var` tags included), the values among them (not a direct target, not an
	 * arrow function's parameter), a closure's `use`, `compact()` of literal names, a function's `global` and
	 * `$GLOBALS['k']`; everything for `$GLOBALS`, a variable variable, `eval` and a function reading by name (`assert()`
	 * of code included); `call_user_func()` of a scope function's literal name as the core's table of PHP versions says.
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

		self::sort($ops);
		foreach ($ops as [, , , , $name, $kind]) {
			if (($kind & self::Names) !== 0) {
				$read->names[$name] = true;
			}

			if (($kind & self::Values) !== 0) {
				$read->values[$name] = true;
			}
		}

		return $read;
	}

	/**
	 * The names a statement assigns, binds or updates, as the header's placement read them: every variable its target
	 * mentions, offsets and closures included.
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
		$names = [];
		foreach (self::variablesIn($stmt->expr->var, $effects->effects(), $effects->declarations()) as $variable) {
			if (is_string($variable->name)) {
				$names[$variable->name] = true;
			}
		}

		return $names;
	}

	/**
	 * @param list<VariableEffect> $list
	 * @param list<Call> $calls
	 * @param list<Declaration> $declarations
	 * @param list<array{int, array{int, int}, int, int, int, string|null, int}> $ops
	 */
	private static function writeOps(array $list, array $calls, array $declarations, int $index, array &$ops): void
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

		$triggers = [];
		foreach ($list as $effect) {
			$at = $effect->getPoint()->getNode();
			if ($effect->getReason()->is(Reason::LIST)) {
				$target = $at instanceof Expr\Assign ? $at->var : ($at instanceof Stmt\Foreach_ ? $at->valueVar : null);
				if ($target instanceof Expr\List_) {
					$triggers[spl_object_id($at)] = [$at, $target];
				}
			}
		}

		foreach ($triggers as [$trigger, $target]) {
			foreach (self::variablesIn($target, $list, $declarations) as $variable) {
				$ops[] = [
					$index,
					self::at($trigger),
					0,
					$variable->getStartFilePos(),
					self::NamesOp,
					is_string($variable->name) ? $variable->name : null,
					$variable->getStartLine(),
				];
			}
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

			if ($kind === VariableEffect::STORE && $reason->is(Reason::BY_REFERENCE)) {
				self::literalArgumentOps($effect, $list, $declarations, $index, $ops);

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
					continue;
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
					continue;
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
	 * An argument whose place is computed from an array literal (`f([$a][0])`) writes, as the old write set took it,
	 * every variable the literal mentions.
	 *
	 * @param list<VariableEffect> $list
	 * @param list<Declaration> $declarations
	 * @param list<array{int, array{int, int}, int, int, int, string|null, int}> $ops
	 */
	private static function literalArgumentOps(
		VariableEffect $store,
		array $list,
		array $declarations,
		int $index,
		array &$ops
	): void
	{
		$at = $store->getPoint()->getNode();
		$base = $store->getPlace() !== null ? $store->getPlace()->getBase() : null;
		if (!$at instanceof Expr\CallLike || (!$base instanceof Expr\Array_ && !$base instanceof Expr\List_)) {
			return;
		}

		foreach (self::variablesIn($base, $list, $declarations) as $variable) {
			$ops[] = [
				$index,
				self::at($at),
				2,
				$variable->getStartFilePos(),
				self::NamesOp,
				is_string($variable->name) ? $variable->name : null,
				$variable->getStartLine(),
			];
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
	 * at the call says (`parse_str()` of one argument and `assert()` of code: an error from PHP 8.0); without such an
	 * effect, as the old sets took it.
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

		return true;
	}

	// The name a write of a place records: its root's, a literal string key's of `$GLOBALS`, null for every variable.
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

		return null;
	}

	private static function itemOf(Expr\Array_ $array, Expr\Variable $variable): ?Node\ArrayItem
	{
		foreach ($array->items as $item) {
			if ($item->byRef && self::covers($item->value, $variable)) {
				return $item;
			}
		}

		return null;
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
	 * Every variable a part of a statement mentions, in source order: by the effects of the statement and, of the
	 * function-likes declared inside the part, by every effect of their bodies.
	 *
	 * @param list<VariableEffect> $list
	 * @param list<Declaration> $declarations
	 * @return list<Expr\Variable>
	 */
	private static function variablesIn(Node $part, array $list, array $declarations): array
	{
		$found = [];
		foreach ($list as $effect) {
			$variable = $effect->getVariable();
			if ($variable !== null && self::covers($part, $variable)) {
				$found[spl_object_id($variable)] = $variable;
			}
		}

		foreach ($declarations as $declaration) {
			if (self::covers($part, $declaration->getNode())) {
				self::bodyVariables($declaration->effects(), $found);
			}
		}

		usort(
			$found,
			static fn (Expr\Variable $a, Expr\Variable $b): int => $a->getStartFilePos() <=> $b->getStartFilePos(),
		);

		return $found;
	}

	/**
	 * @param array<int, Expr\Variable> $found
	 */
	private static function bodyVariables(VariableEffects $body, array &$found): void
	{
		foreach ($body->effects() as $effect) {
			$variable = $effect->getVariable();
			if ($variable !== null) {
				$found[spl_object_id($variable)] = $variable;
			}
		}

		foreach ($body->declarations() as $declaration) {
			self::bodyVariables($declaration->effects(), $found);
		}
	}

	/**
	 * @param list<VariableEffect> $list
	 * @param list<array{int, array{int, int}, int, int, string, bool}> $mentions
	 */
	private static function mentions(array $list, int $index, array &$mentions): void
	{
		$byVariable = [];
		foreach ($list as $effect) {
			$variable = $effect->getVariable();
			$name = $effect->getName();
			$reason = $effect->getReason();
			if (
				$variable === null
				|| $name === null
				|| $reason->is(Reason::ARROW_FUNCTION)
				|| $reason->is(Reason::CLOSURE_USE)
			) {
				continue;
			}

			$id = spl_object_id($variable);
			$byVariable[$id] = [$variable, $name, ($byVariable[$id][2] ?? false) || self::isTarget($effect)];
		}

		foreach ($byVariable as [$variable, $name, $target]) {
			$mentions[] = [$index, self::at($variable), 0, 0, $name, !$target];
		}
	}

	private static function isTarget(VariableEffect $effect): bool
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
				self::callReads($node, $list, $index, $ops, $read);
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
					$read->valuesAll = true;
				}

				continue;
			}

			$id = spl_object_id($variable);
			$byVariable[$id] = [$variable, ($byVariable[$id][1] ?? false) || self::isWritten($effect)];
		}

		foreach ($byVariable as [$variable, $written]) {
			if (!is_string($variable->name) || $variable->name === 'GLOBALS') {
				$read->all = true;
				$read->valuesAll = true;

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
	}

	/**
	 * What a call reads as the old read set took it, by its name (PHP's global function, as for a write): `compact()` its
	 * literal names, a function reading by name everything (`assert()` of code, `call_user_func()` of such a
	 * function's literal name included).
	 *
	 * @param list<VariableEffect> $list
	 * @param list<array{int, array{int, int}, int, int, string, int}> $ops
	 */
	private static function callReads(
		Expr\FuncCall $call,
		array $list,
		int $index,
		array &$ops,
		ReadVariables $read
	): void
	{
		$name = $call->name;
		if (!$name instanceof Node\Name) {
			return;
		}

		$function = $name->toLowerString();
		if ($function === 'compact') {
			$names = self::compactedNames($call, $list);
			if ($names === null) {
				$read->all = true;
				$read->valuesAll = true;

				return;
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
					$read->valuesAll = true;

					return;
				}

				if ($effect->getKind() === VariableEffect::READ) {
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
			$read->valuesAll = true;
		}
	}

	/**
	 * The effects the core gives a scope function called by `call_user_func()` or `call_user_func_array()` of its literal
	 * name, where PHP runs it in the caller's scope at the analysed version (compiled as a direct call, or a dynamic call
	 * below PHP 7.1).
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
	 * The names compact() reads in source order, as the core's effects at the call give them; null when it may read any.
	 *
	 * @param list<VariableEffect> $list
	 * @return list<string>|null
	 */
	private static function compactedNames(Expr\FuncCall $call, array $list): ?array
	{
		$names = [];
		foreach ($list as $effect) {
			if ($effect->getPoint()->getNode() !== $call || $effect->getKind() !== VariableEffect::READ) {
				continue;
			}

			$name = $effect->getName();
			if ($name === null) {
				if ($effect->getTier() !== Tier::NEVER) {
					return null;
				}
			} else {
				$names[] = $name;
			}
		}

		return $names;
	}

	/**
	 * @param list<VariableEffect> $annotations
	 * @param list<array{int, array{int, int}, int, int, string, int}> $ops
	 */
	private static function annotationOps(array $annotations, int $index, array &$ops): void
	{
		foreach ($annotations as $annotation) {
			$name = $annotation->getName();
			if ($name !== null) {
				$ops[] = [$index, self::at($annotation->getPoint()->getNode()), 0, count($ops), $name, self::Names];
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
		self::annotationOps($body->annotations(), $index, $ops);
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
		$globals = [];
		foreach ($body->effects() as $effect) {
			$variable = $effect->getVariable();
			$reason = $effect->getReason();
			if ($effect->getKind() === VariableEffect::EXPOSED && $reason->is(Reason::GLOBAL)) {
				$name = $effect->getName();
				if ($name === null) {
					$read->valuesAll = true;
				} elseif ($variable !== null) {
					$ops[] = [$index, self::at($variable), 1, count($ops), $name, self::Values];
				}

				continue;
			}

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
				$first,
				is_string($key) && !$first->isDynamic() ? $key : null,
				($globals[$id][2] ?? false) || $assigned,
			];
		}

		foreach ($globals as [$first, $key, $assigned]) {
			if ($key === null || $first === null) {
				$read->valuesAll = true;
			} elseif (!$assigned) {
				$ops[] = [$index, self::at($first->getNode()), 1, count($ops), $key, self::Values];
			}
		}

		foreach ($body->declarations() as $declaration) {
			self::globalReads($declaration->effects(), $index, $ops, $read);
		}
	}

	private static function isWritten(VariableEffect $effect): bool
	{
		return self::isTarget($effect)
			|| $effect->getKind() === VariableEffect::UNSET
			|| $effect->getReason()->is(Reason::PARAMETER);
	}

	/**
	 * Where a node is in the order the replaced visitors met it: by its start, an enclosing node first.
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
