<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Integration;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\OriPhpstan\Spaghetti\Toolkit\TempDirectory;
use function array_map;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function glob;
use function is_dir;
use function is_resource;
use function json_decode;
use function preg_replace;
use function proc_close;
use function proc_open;
use function realpath;
use function rmdir;
use function stream_get_contents;
use function unlink;
use const GLOB_BRACE;
use const GLOB_ONLYDIR;
use const PHP_BINARY;

final class FactsCacheTest extends TestCase
{

	private const Root = __DIR__ . '/../..';

	private string $directory;

	protected function setUp(): void
	{
		$this->directory = TempDirectory::inProject('facts');
	}

	protected function tearDown(): void
	{
		self::remove($this->directory);
	}

	public function testCachedFactsBuildTheSameSummariesOnTheFixtures(): void
	{
		$fixtures = glob(self::Root . '/tests/{Unit/*,Integration}/Fixtures', GLOB_BRACE | GLOB_ONLYDIR);
		self::assertNotFalse($fixtures);
		$this->assertSameBuilds(array_map(static fn (string $path): string => (string) realpath($path), $fixtures));
	}

	public function testCachedFactsBuildTheSameSummariesOnASyntheticTree(): void
	{
		SyntheticTree::generate($this->directory . '/tree', 8, 6);
		$tree = (string) realpath($this->directory . '/tree');
		$this->assertSameBuilds([$tree]);

		// An edit parses only the edited file for its facts.
		$part = $tree . '/content/part_0.php';
		file_put_contents($part, (string) preg_replace('~= (\d+);~', '= 1$1;', (string) file_get_contents($part), 1));
		$edited = $this->build(1, [$tree]);
		self::assertSame(1, $edited['statistics']['factMisses']);
		self::assertGreaterThan(0, $edited['statistics']['walks']);

		$cold = $this->build(1, [$tree], true);
		self::assertSame($cold['summaries'], $edited['summaries']);
	}

	/**
	 * @param list<string> $paths
	 */
	private function assertSameBuilds(array $paths): void
	{
		$parsed = $this->build(1, $paths, true);
		self::assertGreaterThan(10, $parsed['files']);
		$parsedAgain = $parsed['statistics']['parses'] - $parsed['statistics']['factMisses'];
		self::assertGreaterThanOrEqual(0, $parsedAgain);

		// The summaries and walks gone, the facts kept: only the walked files are parsed.
		foreach ([1, 4] as $workers) {
			$cached = $this->build($workers, $paths);
			self::assertSame(0, $cached['statistics']['factMisses']);
			self::assertSame($parsed['summaries'], $cached['summaries']);
			self::assertSame($parsed['statistics']['walks'], $cached['statistics']['walks']);
			self::assertSame($parsed['statistics']['contexts'], $cached['statistics']['contexts']);
		}

		self::assertLessThan(
			$this->build(1, $paths)['statistics']['parses'],
			$parsedAgain,
			'only a walked file without a statement to run is parsed again, for its walk',
		);

		$warm = $this->build(1, $paths, false, false);
		self::assertSame(0, $warm['statistics']['parses']);
		self::assertSame(0, $warm['statistics']['factMisses']);
		self::assertSame($parsed['summaries'], $warm['summaries']);
	}

	/**
	 * @param list<string> $paths
	 * @return array{summaries: string, files: int, statistics: array{walks: int, contexts: int, parses: int, factMisses: int}}
	 */
	private function build(int $workers, array $paths, bool $withoutFacts = false, bool $withoutSummaries = true): array
	{
		$cache = $this->directory . '/tmp/orisai-spaghetti';
		if ($withoutSummaries) {
			foreach (self::glob($cache . '/summaries-*.ser') as $file) {
				unlink($file);
			}

			self::remove($cache . '/walks');
		}

		if ($withoutFacts) {
			foreach (self::glob($cache . '/facts-*.ser') as $file) {
				unlink($file);
			}
		}

		$process = proc_open(
			[PHP_BINARY, __DIR__ . '/build-summaries.php', $this->directory . '/tmp', (string) $workers, ...$paths],
			[1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
			$pipes,
		);
		self::assertTrue(is_resource($process));
		$output = (string) stream_get_contents($pipes[1]);
		$errorOutput = (string) stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);
		self::assertSame(0, proc_close($process), $output . $errorOutput);

		/** @var array{summaries: string, files: int, statistics: array{walks: int, contexts: int, parses: int, factMisses: int}} $result */
		$result = json_decode($output, true);

		return $result;
	}

	/**
	 * @return list<string>
	 */
	private static function glob(string $pattern): array
	{
		$files = glob($pattern);

		return $files !== false ? $files : [];
	}

	private static function remove(string $directory): void
	{
		if (!is_dir($directory)) {
			return;
		}

		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS),
			RecursiveIteratorIterator::CHILD_FIRST,
		);
		foreach ($iterator as $file) {
			if ($file instanceof SplFileInfo) {
				$file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
			}
		}

		rmdir($directory);
	}

}
