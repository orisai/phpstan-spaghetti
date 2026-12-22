<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Rule;

use OriPhpstan\Spaghetti\Summary\SummaryStore;

/**
 * What several rule tests share.
 */
final class RuleFixtures
{

	public const HeaderAssign = __DIR__ . '/Fixtures/HeaderAssign';

	public const HeaderAssignTip = 'The header declares it on line %d; the include sites continue with what the file assigns.';

	public const Defined = __DIR__ . '/Fixtures/Defined';

	public const DefinedTip = 'Assign it in the including file, declare it in the header of the file defining it '
		. '(@orisai-spaghetti-var-out) or of the included file reading it (@var), declare the included file a '
		. 'bootstrap file (orisai.spaghetti.bootstrapFiles) or ignore the finding.';

	public const Outputs = __DIR__ . '/Fixtures/Outputs';

	public const Requires = __DIR__ . '/Fixtures/Requires';

	public const RequiresPartly = __DIR__ . '/Fixtures/RequiresPartly';

	public const RequiresDefined = __DIR__ . '/Fixtures/RequiresDefined';

	public const Optional = __DIR__ . '/Fixtures/Optional';

	public const Stops = __DIR__ . '/Fixtures/Stops';

	public const Reach = __DIR__ . '/Fixtures/Reach';

	public const IncludeReach = __DIR__ . '/Fixtures/IncludeReach';

	public const ThrowExpression = __DIR__ . '/Fixtures/ThrowExpression';

	public const Caught = __DIR__ . '/Fixtures/Caught';

	public const ThrowWrites = __DIR__ . '/Fixtures/ThrowWrites';

	public const UnresolvedReach = __DIR__ . '/Fixtures/UnresolvedReach';

	public const ReachingWrites = __DIR__ . '/Fixtures/ReachingWrites';

	public const DeadStops = __DIR__ . '/Fixtures/DeadStops';

	public const CreatedByReference = __DIR__ . '/Fixtures/CreatedByReference';

	public const TerminatingInclude = __DIR__ . '/Fixtures/TerminatingInclude';

	public const ThrowingInclude = __DIR__ . '/Fixtures/ThrowingInclude';

	public const OutputTip = 'The header declares it on line %d; the include sites continue with the declared type.';

	/**
	 * @return list<string>
	 */
	public static function requiresFiles(): array
	{
		$files = [];
		$names = [
			'page',
			'page_missing',
			'page_maybe',
			'list',
			'page_list',
			'page_function',
			'row',
			'page_gone',
			'gone',
			'self',
			'page_self',
			'page_self_maybe',
			'need',
			'page_need',
			'page_need_maybe',
		];
		foreach ($names as $name) {
			$files[] = self::Requires . '/' . $name . '.php';
		}

		return $files;
	}

	/**
	 * @return list<string>
	 */
	public static function requiresPartlyFiles(): array
	{
		$files = [];
		$names = [
			'page_none',
			'page_maybe',
			'page_all',
			'page_weak',
			'page_through',
			'through',
			'partly',
			'defines',
			'weak',
			'page_named',
			'named',
		];
		foreach ($names as $name) {
			$files[] = self::RequiresPartly . '/' . $name . '.php';
		}

		return $files;
	}

	/**
	 * @return list<string>
	 */
	public static function requiresDefinedFiles(): array
	{
		$files = [];
		$names = [
			'page',
			'page_maybe',
			'page_defines',
			'page_definesByInclude',
			'page_unsets',
			'page_extracts',
			'page_outer',
			'page_function',
			'kinds',
			'includes',
			'clears',
			'maybe',
			'byName',
			'first',
			'arguments',
			'jumps',
			'required',
			'optional',
			'needs',
			'defines',
			'definesByInclude',
			'value',
			'unsets',
			'optionalPassed',
			'extracts',
			'outer',
		];
		foreach ($names as $name) {
			$files[] = self::RequiresDefined . '/' . $name . '.php';
		}

		return $files;
	}

	/**
	 * @return list<string>
	 */
	public static function optionalFiles(): array
	{
		$files = [];
		foreach (['page', 'page_wrong', 'page_maybe', 'init', 'unguarded', 'invalid', 'unknown'] as $name) {
			$files[] = self::Optional . '/' . $name . '.php';
		}

		return $files;
	}

	/**
	 * @return list<string>
	 */
	public static function caughtFiles(): array
	{
		return [self::Caught . '/page.php', self::Caught . '/caught.php'];
	}

	/**
	 * @return list<string>
	 */
	public static function reachFiles(): array
	{
		return [self::Reach . '/page.php', self::Reach . '/reach.php'];
	}

	/**
	 * @return list<string>
	 */
	public static function includeReachFiles(): array
	{
		$files = [];
		$names = [
			'page',
			'out',
			'fill',
			'maybe',
			'either',
			'cond',
			'deep',
			'outer',
			'inner',
			'many',
			'part',
			'partly',
			'dropped',
			'hops',
			'hop1',
			'hop2',
			'hop3',
			'hop4',
			'hop5',
			'looped',
			'loop1',
			'loop2',
		];
		foreach ($names as $name) {
			$files[] = self::IncludeReach . '/' . $name . '.php';
		}

		return $files;
	}

	/**
	 * @return list<string>
	 */
	public static function stopsFiles(): array
	{
		$files = [];
		foreach (['page', 'stops', 'misplaced'] as $name) {
			$files[] = self::Stops . '/' . $name . '.php';
		}

		return $files;
	}

	/**
	 * @return list<string>
	 */
	public static function definedFiles(): array
	{
		$files = [];
		foreach (['page', 'bootstrap', 'part', 'configured', 'late', 'counter', 'loop', 'continues', 'counted'] as $name) {
			$files[] = self::Defined . '/' . $name . '.php';
		}

		return $files;
	}

	public static function definedMessage(string $name, string $file): string
	{
		return 'Variable $' . $name . ' read after the include is defined only by included file ' . self::Defined . '/'
			. $file . '.';
	}

	/**
	 * @return list<string>
	 */
	public static function buildOutputs(SummaryStore $store): array
	{
		$files = [];
		foreach (['page', 'out', 'bad', 'returns', 'inout', 'inout_bad', 'invalid', 'open', 'plain', 'join', 'untouched'] as $name) {
			$files[] = self::Outputs . '/' . $name . '.php';
		}

		$store->build($files);

		return $files;
	}

}
