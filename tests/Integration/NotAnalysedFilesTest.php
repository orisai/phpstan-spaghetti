<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Integration;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\OriPhpstan\Spaghetti\Toolkit\TempDirectory;
use function fclose;
use function file_put_contents;
use function getenv;
use function is_array;
use function is_dir;
use function is_resource;
use function is_string;
use function json_decode;
use function mkdir;
use function proc_close;
use function proc_open;
use function rmdir;
use function sort;
use function stream_get_contents;
use function strpos;
use function substr;
use function unlink;
use const PHP_BINARY;

/**
 * Which files are outside the analysed paths: what PHPStan's analyse file finder does not give for paths, run as a
 * project runs it.
 */
final class NotAnalysedFilesTest extends TestCase
{

	private const Root = __DIR__ . '/../..';

	private const Message = ' is outside the analysed paths: what it does is not followed.';

	private string $directory;

	protected function setUp(): void
	{
		$this->directory = TempDirectory::inProject('not-analysed');
		foreach (['src/excluded', 'scanned', 'vendor/lib'] as $directory) {
			@mkdir($this->directory . '/' . $directory, 0777, true);
		}

		file_put_contents(
			$this->directory . '/phpstan.neon',
			"includes:\n\t- " . self::Root . "/extension.neon\n\nparameters:\n\tlevel: max\n\ttmpDir: tmp\n\tpaths:\n\t\t- src\n"
			. "\texcludePaths:\n\t\t- src/excluded\n\tscanDirectories:\n\t\t- scanned\n",
		);
		file_put_contents(
			$this->directory . '/src/page.php',
			"<?php\ninclude __DIR__ . '/part.php';\ninclude __DIR__ . '/excluded/skipped.php';\n"
			. "include __DIR__ . '/../scanned/scanned.php';\ninclude __DIR__ . '/../vendor/lib/lib.php';\n"
			. "include __DIR__ . '/legacy.inc';\ninclude __DIR__ . '/banner.html';\n"
			. "include __DIR__ . '/../vendor/autoload.php';\n",
		);
		file_put_contents($this->directory . '/src/part.php', "<?php\necho 'part';\n");
		file_put_contents($this->directory . '/src/excluded/skipped.php', "<?php\n\$skipped = 1;\n");
		file_put_contents($this->directory . '/scanned/scanned.php', "<?php\n\$scanned = 1;\n");
		file_put_contents($this->directory . '/vendor/lib/lib.php', "<?php\n\$lib = 1;\n");
		file_put_contents($this->directory . '/vendor/autoload.php', "<?php\nreturn null;\n");
		file_put_contents($this->directory . '/src/legacy.inc', "<?php\n\$legacy = 1;\n");
		file_put_contents($this->directory . '/src/banner.html', "<p>Banner</p>\n");
	}

	protected function tearDown(): void
	{
		if (!is_dir($this->directory)) {
			return;
		}

		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator($this->directory, RecursiveDirectoryIterator::SKIP_DOTS),
			RecursiveIteratorIterator::CHILD_FIRST,
		);
		foreach ($iterator as $file) {
			if ($file instanceof SplFileInfo) {
				$file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
			}
		}

		rmdir($this->directory);
	}

	/**
	 * @return iterable<string, array{list<string>}>
	 */
	public static function provideRuns(): iterable
	{
		yield 'in workers' => [[]];
		yield 'in the main process' => [['--debug']];
	}

	/**
	 * @param list<string> $options
	 *
	 * @dataProvider provideRuns
	 */
	public function testFilesTheAnalyseFileFinderDoesNotGiveAreOutsideAndCodeAddedToAStaticFileIsSeen(
		array $options
	): void
	{
		$outside = [
			'page.php:3 Included file src/excluded/skipped.php' . self::Message,
			'page.php:4 Included file scanned/scanned.php' . self::Message,
			'page.php:5 Included file vendor/lib/lib.php' . self::Message,
			'page.php:6 Included file src/legacy.inc' . self::Message,
		];
		self::assertSame($outside, $this->messages($options), 'cold');
		self::assertSame($outside, $this->messages($options), 'warm');

		file_put_contents($this->directory . '/src/banner.html', "<p>Banner</p>\n<?php echo 'now code'; ?>\n");
		$withBanner = [...$outside, 'page.php:7 Included file src/banner.html' . self::Message];
		self::assertSame($withBanner, $this->messages($options), 'the static file got code');

		file_put_contents($this->directory . '/src/banner.html', "<p>Banner</p>\n");
		self::assertSame($outside, $this->messages($options), 'static again');
	}

	public function testComposersAutoloaderInTheConfiguredVendorDirectoryIsNotReported(): void
	{
		$project = $this->directory . '/custom';
		foreach (['src', 'libs/deps/other', 'vendor', 'tools', 'deps2'] as $directory) {
			@mkdir($project . '/' . $directory, 0777, true);
		}

		file_put_contents(
			$project . '/phpstan.neon',
			"includes:\n\t- " . self::Root . "/extension.neon\n\nparameters:\n\tlevel: max\n\ttmpDir: tmp\n\tpaths:\n\t\t- src\n",
		);
		file_put_contents($project . '/composer.json', '{"config": {"vendor-dir": "libs/deps"}}');
		file_put_contents(
			$project . '/src/page.php',
			"<?php\ninclude __DIR__ . '/../libs/deps/autoload.php';\ninclude __DIR__ . '/../vendor/autoload.php';\n"
			. "include __DIR__ . '/../libs/deps/other/lib.php';\ninclude __DIR__ . '/../tools/autoload.php';\n"
			. "include __DIR__ . '/../deps2/autoload.php';\n",
		);
		foreach (['libs/deps/autoload.php', 'vendor/autoload.php', 'libs/deps/other/lib.php', 'tools/autoload.php', 'deps2/autoload.php'] as $file) {
			file_put_contents($project . '/' . $file, "<?php\nreturn null;\n");
		}

		$reported = [
			'page.php:3 Included file vendor/autoload.php' . self::Message,
			'page.php:4 Included file libs/deps/other/lib.php' . self::Message,
			'page.php:5 Included file tools/autoload.php' . self::Message,
		];
		self::assertSame(
			[...$reported, 'page.php:6 Included file deps2/autoload.php' . self::Message],
			$this->messages([], $project),
			'config.vendor-dir',
		);
		self::assertSame($reported, $this->messages([], $project, 'deps2'), 'COMPOSER_VENDOR_DIR');

		file_put_contents($project . '/composer.json', '{}');
		self::assertSame([
			'page.php:2 Included file libs/deps/autoload.php' . self::Message,
			'page.php:4 Included file libs/deps/other/lib.php' . self::Message,
			'page.php:5 Included file tools/autoload.php' . self::Message,
			'page.php:6 Included file deps2/autoload.php' . self::Message,
		], $this->messages([], $project), 'the default vendor directory after composer.json changed');
	}

	/**
	 * @param list<string> $options
	 * @return list<string>
	 */
	private function messages(array $options, ?string $project = null, ?string $vendorDirectory = null): array
	{
		// The project's Composer configuration alone decides; the profile's own COMPOSER and COMPOSER_VENDOR_DIR do not.
		$environment = getenv();
		unset($environment['COMPOSER'], $environment['COMPOSER_VENDOR_DIR']);
		if ($vendorDirectory !== null) {
			$environment['COMPOSER_VENDOR_DIR'] = $vendorDirectory;
		}

		$vendorDirectory = getenv('COMPOSER_VENDOR_DIR');
		$process = proc_open(
			[
				PHP_BINARY,
				self::Root . '/' . (is_string(
					$vendorDirectory,
				) && $vendorDirectory !== '' ? $vendorDirectory : 'vendor')
				. '/bin/phpstan',
				'analyse',
				'--no-progress',
				'--error-format=json',
				'-c',
				'phpstan.neon',
				...$options,
			],
			[1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
			$pipes,
			$project ?? $this->directory,
			$environment,
		);
		self::assertTrue(is_resource($process));
		$output = (string) stream_get_contents($pipes[1]);
		$errorOutput = (string) stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);
		proc_close($process);

		$jsonStart = strpos($output, '{"totals"');
		self::assertNotFalse($jsonStart, $output . $errorOutput);
		$result = json_decode(substr($output, $jsonStart), true);
		self::assertIsArray($result);
		self::assertSame([], $result['errors'] ?? null, $output);
		$files = $result['files'] ?? null;
		self::assertTrue(is_array($files));

		$messages = [];
		foreach ($files as $file => $fileResult) {
			self::assertIsString($file);
			self::assertIsArray($fileResult);
			$fileMessages = $fileResult['messages'] ?? [];
			self::assertIsArray($fileMessages);
			foreach ($fileMessages as $message) {
				self::assertIsArray($message);
				if (($message['identifier'] ?? null) !== 'orisai.spaghetti.includedFileNotAnalysed') {
					continue;
				}

				$line = $message['line'] ?? 0;
				$text = $message['message'] ?? '';
				self::assertIsInt($line);
				self::assertIsString($text);
				$messages[] = substr($file, (int) strpos($file, '/src/') + 5) . ':' . $line . ' ' . $text;
			}
		}

		sort($messages);

		return $messages;
	}

}
