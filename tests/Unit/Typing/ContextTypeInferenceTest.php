<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Typing;

use OriPhpstan\Spaghetti\Summary\SummaryStore;
use OriPhpstan\Spaghetti\Typing\IncludeContexts;
use PHPStan\Testing\TypeInferenceTestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\OriPhpstan\Spaghetti\Extension;
use function array_keys;
use function array_map;
use function basename;
use function count;
use function glob;
use function sort;
use const GLOB_ONLYDIR;

final class ContextTypeInferenceTest extends TypeInferenceTestCase
{

	private const Files = ['first', 'second', 'third', 'shared', 'part', 'nested'];

	private const Asserting = ['first', 'second', 'third'];

	/**
	 * @return iterable<mixed>
	 */
	public static function provideAsserts(): iterable
	{
		self::build();
		foreach (self::Asserting as $name) {
			yield from self::gatherAssertTypes(__DIR__ . '/Fixtures/Context/' . $name . '.php');
		}
	}

	/**
	 * @param mixed ...$args
	 *
	 * @dataProvider provideAsserts
	 */
	public function testAsserts(string $assertType, string $file, ...$args): void
	{
		$this->assertFileAsserts($assertType, $file, ...$args);
	}

	public function testEachPageIsWalkedOnceAndEachIncludedFileOncePerContext(): void
	{
		self::build();
		$walks = [];
		foreach (self::getContainer()->getByType(SummaryStore::class)->all() as $file => $summary) {
			$walks[basename($file, '.php')] = count($summary->contexts);
		}

		// part.php: 'a' (first and third alike), 2, 'loop', the union of shared.php's contexts and its own entry; $copy and
		// $label, which change between the loop's iterations, part.php assigns before reading them, so they do not flow in.
		self::assertSame(
			['first' => 1, 'nested' => 3, 'part' => 5, 'second' => 1, 'shared' => 3, 'third' => 1],
			self::sorted($walks),
		);
	}

	public function testTheAnalysisFindsTheContextOfEveryIncludeSite(): void
	{
		$directories = glob(__DIR__ . '/../*/Fixtures/*', GLOB_ONLYDIR);
		self::assertNotFalse($directories);
		foreach ($directories as $directory) {
			$files = [];
			foreach (new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS),
			) as $file) {
				if ($file instanceof SplFileInfo && $file->getExtension() === 'php') {
					$files[] = $file->getPathname();
				}
			}

			sort($files);
			self::getContainer()->getByType(SummaryStore::class)->build($files);
			$contexts = self::getContainer()->getByType(IncludeContexts::class);
			$misses = $contexts->getMisses();
			foreach ($files as $file) {
				self::processFile($file, static function (): void {
				});
			}

			self::assertSame($misses, $contexts->getMisses(), basename($directory));
		}
	}

	private static function build(): void
	{
		$files = array_map(
			static fn (string $name): string => __DIR__ . '/Fixtures/Context/' . $name . '.php',
			self::Files,
		);
		self::getContainer()->getByType(SummaryStore::class)->build($files);
	}

	/**
	 * @param array<string, int> $walks
	 * @return array<string, int>
	 */
	private static function sorted(array $walks): array
	{
		$names = array_keys($walks);
		sort($names);
		$sorted = [];
		foreach ($names as $name) {
			$sorted[$name] = $walks[$name];
		}

		return $sorted;
	}

	public static function getAdditionalConfigFiles(): array
	{
		return Extension::configs();
	}

}
