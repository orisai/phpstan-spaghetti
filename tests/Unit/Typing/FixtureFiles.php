<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Typing;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use function realpath;
use function sort;
use function strpos;

final class FixtureFiles
{

	/**
	 * Every fixture file of the tests.
	 *
	 * @return iterable<string, array{string}>
	 */
	public static function provide(): iterable
	{
		$files = [];
		$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/../..'));
		foreach ($iterator as $file) {
			if (
				!$file instanceof SplFileInfo
				|| $file->getExtension() !== 'php'
				|| strpos($file->getPathname(), '/Fixtures/') === false
			) {
				continue;
			}

			$files[] = (string) realpath($file->getPathname());
		}

		sort($files);
		foreach ($files as $file) {
			yield $file => [$file];
		}
	}

}
