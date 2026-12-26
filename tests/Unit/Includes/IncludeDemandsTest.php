<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Includes;

use OriPhpstan\Spaghetti\Includes\IncludeDemands;
use OriPhpstan\Spaghetti\Includes\IncludeGraph;
use OriPhpstan\Spaghetti\Includes\IncludeSite;
use PhpParser\Node\Expr\Include_;
use PHPUnit\Framework\TestCase;
use function array_fill_keys;
use function array_keys;
use function array_map;
use function sort;

final class IncludeDemandsTest extends TestCase
{

	public function testAFileGivesItsIncluderWhatTheIncluderAndItsOtherIncludesNeed(): void
	{
		$sites = [
			'page' => [self::site('page', 1, ['header']), self::site('page', 2, ['menu'])],
			'header' => [self::site('header', 1, ['deep'])],
			'menu' => [self::site('menu', 1, ['function'], false, true)],
			'deep' => [],
			'function' => [],
		];

		self::assertSame(
			['page' => [], 'header' => ['m', 'p'], 'menu' => ['h', 'p'], 'deep' => ['h', 'm', 'p'], 'function' => null],
			self::demands(
				$sites,
				['page' => ['p'], 'header' => ['h'], 'menu' => ['m'], 'deep' => ['d'], 'function' => []],
			),
		);
	}

	public function testFilesIncludingEachOtherOnceNeedTheSame(): void
	{
		$sites = [
			'a' => [self::site('a', 1, ['b']), self::site('a', 2, ['b'])],
			'b' => [],
			'c' => [self::site('c', 1, ['e', 'a']), self::site('c', 2, ['d'], true), self::site('c', 3, ['a'], true)],
			'd' => [self::site('d', 1, ['c'], true, false, true)],
			'e' => [self::site('e', 1, ['b'], false, true)],
		];
		$mentioned = [
			'a' => ['v3', 'v4', 'v6'],
			'b' => ['v4'],
			'c' => ['v5', 'v7'],
			'd' => ['v7'],
			'e' => ['v5', 'v6'],
		];
		$reads = [
			'a' => ['v3', 'v4'],
			'b' => ['v4'],
			'c' => ['v6', 'v3', 'v1', 'v2', 'v4'],
			'd' => ['v1', 'v2', 'v3', 'v6', 'v4'],
			'e' => ['v6'],
		];
		$all = ['v1', 'v2', 'v3', 'v4', 'v5', 'v6', 'v7'];

		self::assertEquals(
			['a' => $all, 'b' => null, 'c' => $all, 'd' => $all, 'e' => $all],
			self::demands($sites, $mentioned, $reads),
		);
	}

	/**
	 * @param array<string, list<IncludeSite>> $sites
	 * @param array<string, list<string>> $mentioned
	 * @param array<string, list<string>>|null $reads
	 * @return array<string, list<string>|null>
	 */
	private static function demands(array $sites, array $mentioned, ?array $reads = null): array
	{
		$graph = new IncludeGraph($sites);
		$toSet = static fn (array $names): array => array_fill_keys($names, true);
		$demands = [];
		foreach (
			IncludeDemands::of(
				$graph,
				$graph->getOrder(),
				array_map($toSet, $mentioned),
				array_map($toSet, $reads ?? $mentioned),
			) as $file => $names
		) {
			$demands[$file] = $names === null ? null : array_keys($names);
			if ($demands[$file] !== null) {
				sort($demands[$file]);
			}
		}

		return $demands;
	}

	/**
	 * @param list<string> $targets
	 */
	private static function site(
		string $file,
		int $line,
		array $targets,
		bool $once = false,
		bool $inFunction = false,
		bool $inLoop = false
	): IncludeSite
	{
		return new IncludeSite(
			$file,
			$line,
			$once ? Include_::TYPE_REQUIRE_ONCE : Include_::TYPE_INCLUDE,
			$inFunction,
			$inLoop,
			$targets,
			$line,
		);
	}

}
