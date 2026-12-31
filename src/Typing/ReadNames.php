<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Typing;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\NodeFinder;
use PHPStan\Analyser\Scope;
use PHPStan\Type\Type;
use function array_push;
use function array_values;
use function is_array;
use function is_int;
use function is_string;
use function parse_str;
use const EXTR_OVERWRITE;
use const EXTR_PREFIX_ALL;
use const EXTR_PREFIX_INVALID;
use const EXTR_REFS;

/**
 * The variables a read by name reads, by PHPStan's types of the expressions naming them.
 */
final class ReadNames
{

	/** The expression is the name. */
	public const Name = 'name';

	/** The expression is an argument of compact(): a name or an array of them. */
	public const Compacted = 'compact';

	/** The expression is the call of extract(). */
	public const Extracted = 'extract';

	/** The expression is the call of parse_str(). */
	public const Parsed = 'parse_str';

	/** The expression is the argument of assert(), code where it is a string. */
	public const Asserted = 'assert';

	/**
	 * The key of an expression of a file.
	 */
	public static function key(Node $node): string
	{
		return $node->getStartFilePos() . '-' . $node->getEndFilePos();
	}

	/**
	 * @param list<string> $onceTargets
	 * @param array<int, true> $settled the positions of the reads of variables no write by name may have defined
	 * @return list<string>|null null for any
	 */
	public static function of(Expr $expr, string $kind, Scope $scope, array $onceTargets, array $settled): ?array
	{
		if ($kind === self::Extracted) {
			return self::extracted($expr, $scope, $onceTargets, $settled);
		}

		if ($kind === self::Parsed) {
			$string = $expr instanceof FuncCall ? $expr->getArgs()[0]->value ?? null : null;

			return $string !== null && self::isKnown($string, $scope, $onceTargets, $settled)
				? self::appended($scope->getType($string))
				: null;
		}

		if ($kind === self::Asserted) {
			return ($expr instanceof CallLike || self::isKnown($expr, $scope, $onceTargets, $settled))
				&& $scope->getType($expr)->isString()->no()
					? []
					: null;
		}

		if (!self::isKnown($expr, $scope, $onceTargets, $settled)) {
			return null;
		}

		$type = $scope->getType($expr);

		return $kind === self::Compacted ? self::compacted($type) : WrittenNames::named($type);
	}

	/**
	 * Whether the scope's type of the expression holds: no write by name may have changed a variable in it.
	 *
	 * @param list<string> $onceTargets
	 * @param array<int, true> $settled
	 */
	private static function isKnown(Expr $expr, Scope $scope, array $onceTargets, array $settled): bool
	{
		foreach ((new NodeFinder())->findInstanceOf([$expr], Variable::class) as $variable) {
			$name = is_string($variable->name) ? $variable->name : '';
			if (
				$name !== 'this'
				&& !isset($settled[$variable->getStartFilePos()])
				&& OnceFlags::mayBeDefinedByName($scope, $onceTargets, $name)
			) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The variables whose existence decides what extract() writes.
	 *
	 * @param list<string> $onceTargets
	 * @param array<int, true> $settled
	 * @return list<string>|null
	 */
	private static function extracted(Expr $call, Scope $scope, array $onceTargets, array $settled): ?array
	{
		$args = $call instanceof FuncCall ? $call->getArgs() : [];
		foreach ($args as $arg) {
			if ($arg->unpack || $arg->name !== null) {
				return null;
			}
		}

		if (!isset($args[1]) || !self::isKnown($args[1]->value, $scope, $onceTargets, $settled)) {
			return null;
		}

		$modes = $scope->getType($args[1]->value)->getConstantScalarValues();
		$existing = $modes === [];
		foreach ($modes as $mode) {
			$existing = $existing || !is_int($mode) || (
				($mode & ~EXTR_REFS) !== EXTR_OVERWRITE
				&& ($mode & ~EXTR_REFS) !== EXTR_PREFIX_ALL
				&& ($mode & ~EXTR_REFS) !== EXTR_PREFIX_INVALID
			);
		}

		if (!$existing) {
			return [];
		}

		return self::isKnown($args[0]->value, $scope, $onceTargets, $settled)
			? WrittenNames::keys($scope->getType($args[0]->value))
			: null;
	}

	/**
	 * @return list<string>|null
	 */
	private static function compacted(Type $type): ?array
	{
		if (!$type->isConstantArray()->yes()) {
			return $type->isString()->yes() ? WrittenNames::named($type) : null;
		}

		$names = [];
		foreach ($type->getConstantArrays() as $array) {
			foreach ($array->getValueTypes() as $value) {
				$inner = self::compacted($value);
				if ($inner === null) {
					return null;
				}

				array_push($names, ...$inner);
			}
		}

		return $names;
	}

	/**
	 * The variables parse_str() of one argument appends to where they hold an array.
	 *
	 * @return list<string>|null
	 */
	private static function appended(Type $string): ?array
	{
		$strings = WrittenNames::named($string);
		if ($strings === null) {
			return null;
		}

		$names = [];
		foreach ($strings as $query) {
			parse_str($query, $parsed);
			foreach ($parsed as $name => $value) {
				if (is_array($value)) {
					$names[$name] = (string) $name;
				}
			}
		}

		return array_values($names);
	}

}
