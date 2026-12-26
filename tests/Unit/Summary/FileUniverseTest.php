<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Summary;

use OriPhpstan\Spaghetti\Summary\FileUniverse;
use PHPStan\File\FileFinder;
use PHPStan\Testing\PHPStanTestCase;
use function assert;
use function realpath;

final class FileUniverseTest extends PHPStanTestCase
{

	/** The roots are in the salt of the summaries: a run of one of the configured files finds those of all of them. */
	public function testAnAnalysedPathAddingNoFileIsNoRoot(): void
	{
		$configured = (string) realpath(__DIR__ . '/../Seam');
		$whole = self::universe([$configured], [$configured]);
		self::assertSame([$configured], $whole->getPaths());
		self::assertNotSame([], $whole->getFiles());

		$one = self::universe([$configured], [$whole->getFiles()[0]]);
		self::assertSame([$configured], $one->getPaths());
		self::assertSame($whole->getFiles(), $one->getFiles());

		$other = self::universe([$configured], [__FILE__]);
		self::assertSame([$configured, __FILE__], $other->getPaths());
		self::assertContains(__FILE__, $other->getFiles());

		self::assertSame([], self::universe([], [])->getFiles());
	}

	/**
	 * @param list<string> $paths
	 * @param list<string> $analysedPaths
	 */
	private static function universe(array $paths, array $analysedPaths): FileUniverse
	{
		$finder = self::getContainer()->getService('fileFinderAnalyse');
		assert($finder instanceof FileFinder); // @phpstan-ignore phpstanApi.class

		return new FileUniverse($finder, $paths, $analysedPaths);
	}

}
