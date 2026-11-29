<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Summary;

use OriPhpstan\Spaghetti\Summary\SummarySalt;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionMethod;
use SplFileInfo;
use function realpath;
use function sha1_file;
use function sort;
use const SORT_STRING;

// The facts, the walks and the summaries are salted with every file of the package's code, so a stored summary never
// outlives a change of what a file gives its includers.
final class CodeSaltTest extends TestCase
{

	public function testEveryFileOfThePackageSaltsTheSummaries(): void
	{
		$root = (string) realpath(__DIR__ . '/../../..');
		$expected = [$root . '/extension.neon:' . sha1_file($root . '/extension.neon')];
		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator($root . '/src', RecursiveDirectoryIterator::SKIP_DOTS),
		);
		foreach ($iterator as $file) {
			if ($file instanceof SplFileInfo) {
				$expected[] = $file->getPathname() . ':' . sha1_file($file->getPathname());
			}
		}

		sort($expected, SORT_STRING);

		$roots = new ReflectionMethod(SummarySalt::class, 'packageRoots');
		$roots->setAccessible(true);
		$code = new ReflectionMethod(SummarySalt::class, 'code');
		$code->setAccessible(true);
		$actual = $code->invoke(null, $roots->invoke(null));

		self::assertSame($expected, $actual);
		self::assertContains(
			$root . '/src/Summary/WrittenVariablesVisitor.php:' . sha1_file(
				$root . '/src/Summary/WrittenVariablesVisitor.php',
			),
			$actual,
		);
	}

}
