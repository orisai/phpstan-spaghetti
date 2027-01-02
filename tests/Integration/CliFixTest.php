<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Integration;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\OriPhpstan\Spaghetti\Toolkit\TempDirectory;
use Tests\OriPhpstan\Spaghetti\Unit\Typing\FixtureFixRule;
use function basename;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function getenv;
use function glob;
use function is_array;
use function is_dir;
use function is_resource;
use function is_string;
use function json_decode;
use function ksort;
use function mkdir;
use function proc_close;
use function proc_open;
use function rmdir;
use function stream_get_contents;
use function strpos;
use function substr;
use function unlink;
use const PHP_BINARY;

final class CliFixTest extends TestCase
{

	private const Root = __DIR__ . '/../..';

	private const Fixtures = __DIR__ . '/Fixtures/Fix';

	private string $directory;

	protected function setUp(): void
	{
		$this->directory = TempDirectory::inProject('cli-fix');
		@mkdir($this->directory . '/src', 0777, true);
		foreach (self::sources(self::Fixtures . '/src') as $name => $contents) {
			file_put_contents($this->directory . '/src/' . $name, $contents);
		}

		file_put_contents(
			$this->directory . '/phpstan.neon',
			"includes:\n\t- " . self::Root . "/extension.neon\n\nparameters:\n"
				. "\tlevel: max\n\tprojectType: closed\n\ttmpDir: tmp\n\tpaths:\n\t\t- src\n\n"
			. "services:\n\t-\n\t\tclass: " . FixtureFixRule::class . "\n\t\ttags: [phpstan.rules.rule]\n",
		);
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

	public function testFixableErrorsInScriptsWithMarkers(): void
	{
		$expected = [
			'footer.php' => ['3: notIdentical.alwaysTrue', '4: cast.useless'],
			'guarded.php' => [
				'6: tests.oldString (fixable)',
				'6: notIdentical.alwaysTrue',
				'7: tests.oldString (fixable)',
				'7: notIdentical.alwaysTrue',
				'8: catch.neverThrown',
				'9: tests.oldString (fixable)',
				'11: tests.oldString (fixable)',
			],
			'header.php' => ['4: cast.useless (fixable)'],
			'page.php' => ['6: cast.useless (fixable)', '7: tests.oldString (fixable)', '9: cast.useless'],
			'stops.php' => ['5: deadCode.unreachable'],
		];

		self::assertSame($expected, $this->errors([]), 'in a worker');
		self::assertSame($expected, $this->errors(['--debug']), 'in the main process');

		$this->phpstan(['--fix']);
		self::assertSame(self::sources(self::Fixtures . '/expected'), self::sources($this->directory . '/src'));
		self::assertSame(
			[
				'footer.php' => ['3: notIdentical.alwaysTrue', '4: cast.useless'],
				'guarded.php' => [
					'6: notIdentical.alwaysTrue',
					'7: notIdentical.alwaysTrue',
					'8: catch.neverThrown',
				],
				'page.php' => ['9: cast.useless'],
				'stops.php' => ['5: deadCode.unreachable'],
			],
			$this->errors([]),
			'after the fix',
		);
	}

	public function testFixInTheMainProcess(): void
	{
		$this->phpstan(['--fix', '--debug']);
		self::assertSame(self::sources(self::Fixtures . '/expected'), self::sources($this->directory . '/src'));
	}

	/**
	 * @return array<string, string>
	 */
	private static function sources(string $directory): array
	{
		$sources = [];
		$files = glob($directory . '/*.php');
		self::assertNotFalse($files);
		foreach ($files as $file) {
			$sources[basename($file)] = (string) file_get_contents($file);
		}

		ksort($sources);

		return $sources;
	}

	/**
	 * @param list<string> $options
	 * @return array<string, list<string>>
	 */
	private function errors(array $options): array
	{
		$output = $this->phpstan(['--error-format=json', ...$options]);
		$jsonStart = strpos($output, '{"totals"');
		self::assertNotFalse($jsonStart, $output);
		$result = json_decode(substr($output, $jsonStart), true);
		self::assertIsArray($result, $output);
		self::assertSame([], $result['errors'] ?? null, $output);
		$files = $result['files'] ?? null;
		self::assertTrue(is_array($files));

		$errors = [];
		foreach ($files as $file => $fileResult) {
			self::assertIsString($file);
			self::assertIsArray($fileResult);
			$messages = $fileResult['messages'] ?? [];
			self::assertIsArray($messages);
			foreach ($messages as $message) {
				self::assertIsArray($message);
				$line = $message['line'] ?? null;
				$identifier = $message['identifier'] ?? null;
				self::assertIsInt($line);
				self::assertIsString($identifier);
				$errors[basename($file)][] = $line . ': ' . $identifier
					. (($message['fixable'] ?? false) === true ? ' (fixable)' : '');
			}
		}

		ksort($errors);

		return $errors;
	}

	/**
	 * @param list<string> $options
	 */
	private function phpstan(array $options): string
	{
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
				'-c',
				'phpstan.neon',
				...$options,
			],
			[1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
			$pipes,
			$this->directory,
		);
		self::assertTrue(is_resource($process));
		$output = (string) stream_get_contents($pipes[1]);
		$errorOutput = (string) stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);
		proc_close($process);
		self::assertStringNotContainsString('Internal error', $output . $errorOutput);
		self::assertStringNotContainsString('Seed', $output . $errorOutput);

		return $output . $errorOutput;
	}

}
