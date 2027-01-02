<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Typing;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Include_;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\InterpolatedString;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use function array_push;
use function array_values;
use function count;
use function in_array;
use function is_string;
use function strtolower;

/**
 * The places of a body that may define a variable the code does not name there: `extract()`, a write of `$$name` or of a
 * key of `$GLOBALS`, `eval`, an include in a larger expression.
 *
 * @phpstan-type Write array{Expr, CallLike|null, int}
 */
final class ByNameWrites
{

	/**
	 * What the node itself writes by name once it is evaluated, not what is inside it.
	 *
	 * @param int $phpVersionId the analysed PHP version (`PHP_VERSION_ID` format)
	 * @return list<Write> each write as its target or the expression that writes, with the call that may take the target
	 *     by reference and the position of the argument
	 */
	public static function of(Node $node, int $phpVersionId): array
	{
		if ($node instanceof Expr\Eval_ || $node instanceof Include_) {
			return [[$node, null, 0]];
		}

		if ($node instanceof FuncCall && self::writesTheScope($node, $phpVersionId)) {
			return [[$node, null, 0]];
		}

		if ($node instanceof CallLike) {
			$writes = [];
			foreach (array_values($node->getRawArgs()) as $position => $arg) {
				if ($arg instanceof Node\Arg) {
					foreach (self::ofTargets([$arg->value]) as [$target]) {
						$writes[] = [$target, $node, $position];
					}
				}
			}

			return $writes;
		}

		$targets = [];
		if (
			$node instanceof Expr\Assign
			|| $node instanceof Expr\AssignOp
			|| $node instanceof Expr\PreInc
			|| $node instanceof Expr\PreDec
			|| $node instanceof Expr\PostInc
			|| $node instanceof Expr\PostDec
		) {
			$targets[] = $node->var;
		} elseif ($node instanceof Expr\AssignRef) {
			$targets = [$node->var, $node->expr];
		} elseif ($node instanceof Stmt\Global_) {
			$targets = $node->vars;
		} elseif ($node instanceof Expr\Array_) {
			foreach ($node->items as $item) {
				if ($item->byRef) {
					$targets[] = $item->value;
				}
			}
		}

		return self::ofTargets($targets);
	}

	/**
	 * @param array<Expr> $targets
	 * @return list<Write>
	 */
	public static function ofTargets(array $targets): array
	{
		$writes = [];
		foreach ($targets as $target) {
			if ($target instanceof Expr\List_ || $target instanceof Expr\Array_) {
				$items = [];
				foreach ($target->items as $item) {
					if ($item !== null) {
						$items[] = $item->value;
					}
				}

				array_push($writes, ...self::ofTargets($items));

				continue;
			}

			while ($target instanceof ArrayDimFetch && !self::isGlobals($target->var)) {
				$target = $target->var;
			}

			if ($target instanceof ArrayDimFetch || ($target instanceof Variable && !is_string($target->name))) {
				$writes[] = [$target, null, 0];
			}
		}

		return $writes;
	}

	/**
	 * Whether the names the target has depend on a variable the statement assigns.
	 */
	public static function dependsOnAssigned(Expr $target, Stmt $stmt): bool
	{
		$finder = new NodeFinder();
		$read = [];
		foreach ($finder->findInstanceOf([$target], Variable::class) as $variable) {
			if (is_string($variable->name) && $variable->name !== 'GLOBALS') {
				$read[$variable->name] = true;
			}
		}

		if ($read === []) {
			return false;
		}

		foreach ($finder->findInstanceOf([$stmt], Expr::class) as $assign) {
			if (
				!$assign instanceof Expr\Assign
				&& !$assign instanceof Expr\AssignOp
				&& !$assign instanceof Expr\AssignRef
			) {
				continue;
			}

			foreach ($finder->findInstanceOf([$assign->var], Variable::class) as $variable) {
				if (
					!self::isInside($variable, $target)
					&& (!is_string($variable->name) || isset($read[$variable->name]))
				) {
					return true;
				}
			}
		}

		return false;
	}

	private static function isInside(Node $node, Node $outer): bool
	{
		return $outer->getStartFilePos() <= $node->getStartFilePos() && $node->getEndFilePos() <= $outer->getEndFilePos();
	}

	/**
	 * Whether the node uses variables by name in any way, a read included.
	 */
	public static function isByName(Node $node): bool
	{
		return ($node instanceof Variable && (!is_string($node->name) || $node->name === 'GLOBALS'))
			|| $node instanceof Expr\Eval_
			|| (
				$node instanceof FuncCall
				&& $node->name instanceof Name
				&& in_array(
					$node->name->toLowerString(),
					['compact', 'extract', 'parse_str', 'mb_parse_str', 'call_user_func', 'call_user_func_array'],
					true,
				)
			);
	}

	public static function isGlobals(Expr $expr): bool
	{
		return $expr instanceof Variable && $expr->name === 'GLOBALS';
	}

	/**
	 * Whether PHP lets the call write the variables of the scope it is in: `extract()`, below PHP 8.0 `parse_str()` of one
	 * argument and `assert()` of code, and these by `call_user_func()` of a literal name.
	 */
	private static function writesTheScope(FuncCall $call, int $phpVersionId): bool
	{
		if (!$call->name instanceof Name || $call->isPartialFunctionApplication()) {
			return false;
		}

		$function = $call->name->toLowerString();
		$args = $call->getArgs();
		if ($function === 'call_user_func' || $function === 'call_user_func_array') {
			$called = $args[0]->value ?? null;

			return $called instanceof String_
				&& in_array(
					strtolower($called->value),
					['extract', '\extract', 'parse_str', '\parse_str', 'mb_parse_str', '\mb_parse_str'],
					true,
				);
		}

		if ($function === 'extract') {
			return true;
		}

		if ($phpVersionId >= 80_000) {
			return false;
		}

		return (($function === 'parse_str' || $function === 'mb_parse_str') && count($args) < 2)
			|| (
				$function === 'assert'
				&& isset($args[0])
				&& (
					$args[0]->value instanceof String_
					|| $args[0]->value instanceof InterpolatedString
					|| $args[0]->value instanceof Expr\BinaryOp\Concat
				)
			);
	}

}
