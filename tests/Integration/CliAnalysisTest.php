<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Integration;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\OriPhpstan\Spaghetti\Toolkit\TempDirectory;
use function basename;
use function fclose;
use function file_put_contents;
use function getenv;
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

final class CliAnalysisTest extends TestCase
{

	private const Root = __DIR__ . '/../..';

	private string $directory;

	protected function setUp(): void
	{
		$this->directory = TempDirectory::inProject('cli');
		@mkdir($this->directory, 0777, true);
		file_put_contents(
			$this->directory . '/phpstan.neon',
			"includes:\n\t- " . self::Root . "/extension.neon\n\nparameters:\n\tlevel: max\n\tphpVersion: 80200\n\ttmpDir: tmp\n"
			. "\tpaths:\n\t\t- " . self::Root . "/tests/Integration/Fixtures/Cli\n",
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

	public function testWorkersAndTheResultCacheSeeTheSameTypes(): void
	{
		$expected = [
			'header.php' => ['3: Dumped type: 5|\'x\''],
			'menu.php' => ['3: Dumped type: \'Title\''],
			'page.php' => ['10: Dumped type: \'Title\'', '11: Dumped type: array{\'home\'}', '12: Dumped type: mixed'],
		];

		self::assertSame($expected, $this->analyse([]), 'cold, in a worker');
		self::assertSame($expected, $this->analyse([]), 'warm');
		self::assertSame($expected, $this->analyse(['--debug']), 'in the main process');
	}

	private static function vendorDirectory(): string
	{
		$vendorDirectory = getenv('COMPOSER_VENDOR_DIR');

		return is_string($vendorDirectory) && $vendorDirectory !== '' ? $vendorDirectory : 'vendor';
	}

	/**
	 * @param list<string> $options
	 * @return array<string, list<string>>
	 */
	private function analyse(array $options): array
	{
		$process = proc_open(
			[
				PHP_BINARY,
				self::Root . '/' . self::vendorDirectory() . '/bin/phpstan',
				'analyse',
				'--no-progress',
				'--error-format=json',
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

		$jsonStart = strpos($output, '{"totals"');
		self::assertNotFalse($jsonStart, $output . $errorOutput);
		$result = json_decode(substr($output, $jsonStart), true);
		self::assertIsArray($result, $output . $errorOutput);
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
				if (($message['identifier'] ?? null) !== 'phpstan.dumpType') {
					continue;
				}

				$line = $message['line'] ?? null;
				$text = $message['message'] ?? null;
				self::assertIsInt($line);
				self::assertIsString($text);
				$messages[basename($file)][] = $line . ': ' . $text;
			}
		}

		ksort($messages);

		return $messages;
	}

}
