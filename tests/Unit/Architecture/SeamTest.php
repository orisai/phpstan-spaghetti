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

	public function testOnlyTheSeamNamespaceUsesPhpstanNetteAndTheTracingCore(): void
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

			$content = (string) file_get_contents($file->getPathname());
			if (
				strpos($content, 'OriPhpstan\\Nette\\') !== false
				|| strpos($content, 'OriPhpstan\\Trace\\') !== false
			) {
				$offenders[] = $relative;
			}
		}

		sort($offenders);
		self::assertSame([], $offenders);
	}

}
