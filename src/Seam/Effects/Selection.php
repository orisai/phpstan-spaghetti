<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Seam\Effects;

use OriPhpstan\Trace\Facts\Reason;
use OriPhpstan\Trace\Facts\VariableEffect;
use OriPhpstan\Trace\Facts\VariableEffects;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use function array_pop;
use function count;
use function is_string;
use function ksort;
use function spl_object_id;
use function strtolower;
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

	/**
	 * W-syn and First of the per-file facts, as `WrittenVariablesVisitor` collected them: the targets of writes, unset()
	 * and bindings (an offset or a property by its root, `$GLOBALS['k']` as `$k`, every variable a destructuring target
	 * mentions, offsets included), every argument of a call, everything for a write by name; whether a name's first
	 * mention in source order is no direct target.
	 *
	 * @param list<array{Stmt|null, Residue}> $parts
	 */
	public static function writtenAsPerFileFacts(VariableEffects $effects, array $parts): WrittenVariables
	{
		$ops = [];
		$mentions = [];
		foreach ($parts as $index => [$stmt, $residue]) {
			if ($stmt === null) {
				continue;
			}

			$list = $effects->effectsIn([$stmt]);
			self::writeOps($list, $residue, $index, $ops);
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

		foreach ($parts as [, $residue]) {
			$written->all = $written->all || $residue->writeAll;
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
	 * `$GLOBALS['k']`; everything for `$GLOBALS`, a variable variable, `eval` and a function reading by name.
	 *
	 * @param list<array{Stmt|null, Residue}> $parts
	 */
	public static function readAsPerFileFacts(VariableEffects $effects, array $parts): ReadVariables
	{
		$read = new ReadVariables();
		$ops = [];
		foreach ($parts as $index => [$stmt, $residue]) {
			if ($stmt !== null) {
				self::readOps($effects->effectsIn([$stmt]), [], $index, $ops, $read);
			}

			foreach ($residue->arrows as [$arrow, $outer]) {
				$arrowEffects = VariableEffects::of($arrow)->effects();
				$parameters = $outer;
				foreach ($arrowEffects as $effect) {
					$name = $effect->getName();
					if ($name !== null && $effect->getReason()->is(Reason::PARAMETER)) {
						$parameters[$name] = true;
					}
				}

				self::readOps($arrowEffects, $parameters, $index, $ops, $read);
			}

			foreach ($residue->reads as [$position, , $name, $kind]) {
				$ops[] = [$index, $position, $kind === Residue::Names ? 0 : 1, count($ops), $name, $kind];
			}

			$read->all = $read->all || $residue->readAll;
			$read->valuesAll = $read->valuesAll || $residue->valuesAll;
		}

		self::sort($ops);
		foreach ($ops as [, , , , $name, $kind]) {
			if (($kind & Residue::Names) !== 0) {
				$read->names[$name] = true;
			}

			if (($kind & Residue::Values) !== 0) {
				$read->values[$name] = true;
			}
		}

		return $read;
	}

	/**
	 * The names a statement assigns, binds or updates, as the header's placement read them: every variable its target
	 * mentions, offsets included.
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

		$target = $stmt->expr->var;
		$effects = VariableEffects::of(new Stmt\Function_(new Identifier('{statement}'), ['stmts' => [$stmt]]));
		foreach ($effects->closuresInWrittenPlaces([$stmt]) as $closure) {
			if (self::covers($target, $closure->getNode())) {
				return self::mentioned($target);
			}
		}

		$found = [];
		foreach ($effects->effects() as $effect) {
			$variable = $effect->getVariable();
			if ($variable !== null && is_string($variable->name) && self::covers($target, $variable)) {
				$found[$variable->getStartFilePos()] = $variable->name;
			}
		}

		ksort($found);
		$names = [];
		foreach ($found as $name) {
			$names[$name] = true;
		}

		return $names;
	}

	/**
	 * @param array<Node> $args
	 */
	public static function readsByName(string $function, array $args): bool
	{
		if ($function === 'extract' || $function === 'get_defined_vars') {
			return true;
		}

		if ($function === 'parse_str' || $function === 'mb_parse_str') {
			return count($args) < 2;
		}

		// PHP < 8 evaluates a string assertion as code.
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
	 * The literal names compact() reads, in the order the read set took them; null when it may read any.
	 *
	 * @return list<string>|null
	 */
	public static function compactedNames(Expr\FuncCall $call): ?array
	{
		$names = [];
		$pending = [];
		foreach ($call->args as $arg) {
			if (!$arg instanceof Node\Arg || $arg->unpack) {
				return null;
			}

			$pending[] = $arg->value;
		}

		while ($pending !== []) {
			$value = array_pop($pending);
			if ($value instanceof String_) {
				$names[] = $value->value;
			} elseif ($value instanceof Expr\Array_) {
				foreach ($value->items as $item) {
					if ($item->unpack) {
						return null;
					}

					$pending[] = $item->value;
				}
			} else {
				return null;
			}
		}

		return $names;
	}

	/**
	 * @param list<VariableEffect> $list
	 * @param list<array{int, array{int, int}, int, int, int, string|null, int}> $ops
	 */
	private static function writeOps(array $list, Residue $residue, int $index, array &$ops): void
	{
		foreach ($residue->lists as [$trigger, $target]) {
			$found = [];
			foreach ($residue->closures as $closure) {
				if (self::covers($target, $closure)) {
					$found = null;

					break;
				}
			}

			if ($found !== null) {
				foreach ($list as $effect) {
					$variable = $effect->getVariable();
					if ($variable !== null && self::covers($target, $variable)) {
						$found[spl_object_id($variable)] = $variable;
					}
				}
			}

			foreach ($found ?? (new NodeFinder())->findInstanceOf([$target], Expr\Variable::class) as $variable) {
				$ops[] = [
					$index,
					Residue::at($trigger),
					0,
					$variable->getStartFilePos(),
					self::NamesOp,
					is_string($variable->name) ? $variable->name : null,
					$variable->getStartLine(),
				];
			}
		}

		foreach ($residue->writes as [$position, , $name, $line]) {
			$ops[] = [$index, $position, 2, count($ops), self::NamesOp, $name, $line];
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
			$position = Residue::at($at);
			if ($reason->is(Reason::LIST) || $variable === null) {
				if ($reason->is(Reason::INCLUDE)) {
					$ops[] = [$index, $position, 0, $order, self::IncludeOp, null, $at->getStartLine()];
				} elseif (
					$reason->is(Reason::EVAL)
					|| (
						$reason->is(Reason::SCOPE_BY_NAME)
						&& $at instanceof Expr\FuncCall
						&& isset($residue->writingCalls[spl_object_id($at)])
					)
				) {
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

				$position = Residue::at($item);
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
				if (isset($residue->writingCalls[spl_object_id($at)])) {
					continue;
				}

				$op = self::ArgumentOp;
				$place = $direct ? $variable : self::coveringOf(self::argumentValues($at), $variable);
			}

			if ($place === null) {
				continue;
			}

			[$name, $line] = self::rootName($place, $variable);
			$ops[] = [$index, $position, $sub, $order, $op, $name, $line];
		}
	}

	/**
	 * The name a write of a place records: its root's, a literal key's of `$GLOBALS`, null for every variable.
	 *
	 * @return array{string|null, int}
	 */
	private static function rootName(Expr $place, Expr\Variable $root): array
	{
		$above = null;
		$node = $place;
		while ($node !== $root && (
			$node instanceof Expr\ArrayDimFetch
			|| $node instanceof Expr\PropertyFetch
			|| $node instanceof Expr\NullsafePropertyFetch
		)) {
			$above = $node;
			$node = $node->var;
		}

		if ($above instanceof Expr\ArrayDimFetch && $root->name === 'GLOBALS') {
			return [$above->dim instanceof String_ ? $above->dim->value : null, $root->getStartLine()];
		}

		return [is_string($root->name) ? $root->name : null, $root->getStartLine()];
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
			$mentions[] = [$index, Residue::at($variable), 0, 0, $name, !$target];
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
	 * @param array<string, true> $parameters
	 * @param list<array{int, array{int, int}, int, int, string, int}> $ops
	 */
	private static function readOps(array $list, array $parameters, int $index, array &$ops, ReadVariables $read): void
	{
		$byVariable = [];
		foreach ($list as $effect) {
			$reason = $effect->getReason();
			$variable = $effect->getVariable();
			if ($reason->is(Reason::ARROW_FUNCTION)) {
				continue;
			}

			if ($reason->is(Reason::CLOSURE_USE)) {
				$name = $effect->getName();
				if ($name !== null && $effect->getKind() === VariableEffect::EXPOSED) {
					$at = $effect->getPoint()->getNode();
					$ops[] = [$index, Residue::at($at), 1, count($ops), $name, Residue::Names | Residue::Values];
				}

				continue;
			}

			if ($variable === null) {
				$at = $effect->getPoint()->getNode();
				if ($reason->is(Reason::EVAL)) {
					$read->all = true;
					$read->valuesAll = true;
				} elseif (
					$reason->is(Reason::SCOPE_BY_NAME)
					&& $at instanceof Expr\FuncCall
					&& $at->name instanceof Node\Name
				) {
					$function = strtolower($at->name->getLast());
					$names = $function === 'compact' ? self::compactedNames($at) : [];
					if ($names === null || self::readsByName($function, $at->args)) {
						$read->all = true;
						$read->valuesAll = true;
					} else {
						foreach ($names as $name) {
							$ops[] = [$index, Residue::at($at), 1, count(
								$ops,
							), $name, Residue::Names | Residue::Values];
						}
					}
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
				Residue::at($variable),
				1,
				0,
				$variable->name,
				$written || isset($parameters[$variable->name]) ? Residue::Names : Residue::Names | Residue::Values,
			];
		}
	}

	private static function isWritten(VariableEffect $effect): bool
	{
		return self::isTarget($effect)
			|| $effect->getKind() === VariableEffect::UNSET
			|| $effect->getReason()->is(Reason::PARAMETER);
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

	/**
	 * @return array<string, true>
	 */
	private static function mentioned(Expr $target): array
	{
		$names = [];
		foreach ((new NodeFinder())->findInstanceOf([$target], Expr\Variable::class) as $variable) {
			if (is_string($variable->name)) {
				$names[$variable->name] = true;
			}
		}

		return $names;
	}

}
