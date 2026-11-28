<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Architecture;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use function dirname;
use function file_get_contents;
use function in_array;
use function is_array;
use function preg_match;
use function sort;
use function str_replace;
use function strlen;
use function strpos;
use function substr;
use function token_get_all;
use const T_CONSTANT_ENCAPSED_STRING;
use const T_ENCAPSED_AND_WHITESPACE;

// CI installs only the vendor directory of the profile under test and has no checkout of orisai/phpstan-nette beside
// this one: a test or tool naming ./vendor or ../phpstan-nette passes locally only (COMPOSER_VENDOR_DIR names the
// directory of the profile, the sibling is its orisai/phpstan-nette).
final class ProfileVendorPathsTest extends TestCase
{

	// PHPStan's phar holds a /vendor/ of its own; the project a test generates has one.
	private const Allowed = [
		'tests/Integration/NotAnalysedFilesTest.php',
		'tests/Unit/PhpstanApi/ReportingParametersTest.php',
	];

	public function testNoTestOrToolNamesThePrimaryVendorDirectoryOrTheSiblingCheckout(): void
	{
		$root = dirname(__DIR__, 3);
		$found = [];
		foreach (['tests', 'tools'] as $directory) {
			$iterator = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator($root . '/' . $directory, RecursiveDirectoryIterator::SKIP_DOTS),
			);
			foreach ($iterator as $file) {
				if (!$file instanceof SplFileInfo || !in_array($file->getExtension(), ['php', 'neon'], true)) {
					continue;
				}

				$path = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
				if (strpos($path, '/Fixtures/') !== false || in_array($path, self::Allowed, true)) {
					continue;
				}

				$code = (string) file_get_contents($file->getPathname());
				foreach ($file->getExtension() === 'php' ? self::strings($code) : [$code] as $string) {
					if (preg_match('~^[\'"]/vendor/|\.\./vendor/|\.\./\{?phpstan-nette~m', $string) === 1) {
						$found[] = $path;

						break;
					}
				}
			}
		}

		sort($found);
		self::assertSame([], $found);
	}

	/**
	 * @return list<string>
	 */
	private static function strings(string $code): array
	{
		$strings = [];
		foreach (token_get_all($code) as $token) {
			if (
				is_array($token)
				&& in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)
			) {
				$strings[] = $token[1];
			}
		}

		return $strings;
	}

}
