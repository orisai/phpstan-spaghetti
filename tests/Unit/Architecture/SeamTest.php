<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Architecture;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use function file_get_contents;
use function sort;
use function strlen;
use function strpos;
use function substr;

final class SeamTest extends TestCase
{

	public function testOnlyTheSeamNamespaceUsesPhpstanNette(): void
	{
		$source = __DIR__ . '/../../../src/';
		$offenders = [];
		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator($source, RecursiveDirectoryIterator::SKIP_DOTS),
		);
		foreach ($iterator as $file) {
			if (!$file instanceof SplFileInfo) {
				continue;
			}

			$relative = substr($file->getPathname(), strlen($source));
			if (strpos($relative, 'Seam/') === 0) {
				continue;
			}

			if (strpos((string) file_get_contents($file->getPathname()), 'OriPhpstan\\Nette\\') !== false) {
				$offenders[] = $relative;
			}
		}

		sort($offenders);
		self::assertSame([], $offenders);
	}

}
