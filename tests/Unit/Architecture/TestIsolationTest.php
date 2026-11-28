<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Architecture;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use function basename;
use function count;
use function dirname;
use function explode;
use function file_get_contents;
use function in_array;
use function is_array;
use function sort;
use function str_replace;
use function strlen;
use function strpos;
use function substr;
use function token_get_all;
use const T_STRING;

// PHPUnit refuses a test file whose class is already declared when it loads it ("Class … could not be found"), and a
// test naming another test class declares it through the autoloader, so the suite passed or failed by the order in
// which paratest's workers got the files. Shared constants and helpers live in classes that are not tests.
final class TestIsolationTest extends TestCase
{

	public function testNoFileOfTheTestsNamesATestClassOfAnotherFile(): void
	{
		$root = dirname(__DIR__, 3);
		$files = [];
		$tests = [];
		foreach (['tests', 'tools'] as $directory) {
			$iterator = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator($root . '/' . $directory, RecursiveDirectoryIterator::SKIP_DOTS),
			);
			foreach ($iterator as $file) {
				if (
					!$file instanceof SplFileInfo
					|| $file->getExtension() !== 'php'
					|| strpos($file->getPathname(), '/Fixtures/') !== false
				) {
					continue;
				}

				$files[] = $file->getPathname();
				$name = basename($file->getPathname(), '.php');
				if (substr($name, -4) === 'Test') {
					$tests[] = $name;
				}
			}
		}

		$found = [];
		foreach ($files as $file) {
			$own = basename($file, '.php');
			foreach (token_get_all((string) file_get_contents($file)) as $token) {
				if (!is_array($token) || ($token[0] !== T_STRING && strpos($token[1], '\\') === false)) {
					continue;
				}

				$segments = explode('\\', $token[1]);
				$name = $segments[count($segments) - 1];
				if ($name !== $own && in_array($name, $tests, true)) {
					$found[] = str_replace('\\', '/', substr($file, strlen($root) + 1)) . ' names ' . $name;
				}
			}
		}

		sort($found);
		self::assertSame([], $found);
	}

}
