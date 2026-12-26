<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Includes;

use OriPhpstan\Spaghetti\Includes\IncludeGraph;
use OriPhpstan\Spaghetti\Includes\IncludeSite;
use PhpParser\Node\Expr\Include_;
use PHPUnit\Framework\TestCase;
use function array_keys;
use function array_map;

final class IncludeGraphReachTest extends TestCase
{

	public function testAFileReachesTheTargetsOfWhatItIncludesAtAnyDepthAndInFunctions(): void
	{
		$reach = self::reach([
			'page' => [['header'], ['lib']],
			'header' => [['menu']],
			'menu' => [['deep', true]],
			'deep' => [],
			'lib' => [],
			'plain' => [],
			'other' => [['plain'], ['lib']],
		], ['lib', 'deep']);

		self::assertSame(
			['page' => ['lib', 'deep'], 'header' => ['deep'], 'menu' => ['deep'], 'other' => ['lib']],
			$reach,
		);
	}

	public function testAnIncludeThatCannotBeFollowedMayReachAny(): void
	{
		$reach = self::reach([
			'page' => [['header']],
			'header' => [[null]],
			'other' => [['lib']],
			'lib' => [],
		], ['lib']);

		self::assertSame(['page' => null, 'header' => null, 'other' => ['lib']], $reach);
	}

	public function testFilesIncludingEachOtherReachTheSame(): void
	{
		$reach = self::reach([
			'a' => [['b']],
			'b' => [['c']],
			'c' => [['a'], ['lib']],
			'lib' => [],
		], ['lib', 'a']);

		self::assertEqualsCanonicalizing(['lib', 'a'], $reach['a'] ?? null);
		self::assertEqualsCanonicalizing(['lib', 'a'], $reach['b'] ?? null);
		self::assertEqualsCanonicalizing(['lib', 'a'], $reach['c'] ?? null);
	}

	/**
	 * @param array<string, list<array{0: string|null, 1?: bool}>> $includes by file the target of each site, null: not
	 *     known, and whether the site is in a function
	 * @param list<string> $targets
	 * @return array<string, list<string>|null> of the files that reach a target
	 */
	private static function reach(array $includes, array $targets): array
	{
		$sites = [];
		foreach ($includes as $file => $ofFile) {
			$sites[$file] = [];
			foreach ($ofFile as $line => $site) {
				$sites[$file][] = new IncludeSite(
					$file,
					$line,
					Include_::TYPE_INCLUDE_ONCE,
					$site[1] ?? false,
					false,
					$site[0] !== null ? [$site[0]] : null,
					$line,
				);
			}
		}

		$reach = (new IncludeGraph($sites))->reachOf($targets);
		$reaching = [];
		foreach (array_keys($includes) as $file) {
			if ($reach[$file] !== []) {
				$reaching[$file] = $reach[$file] !== null ? array_map('strval', array_keys($reach[$file])) : null;
			}
		}

		return $reaching;
	}

}
