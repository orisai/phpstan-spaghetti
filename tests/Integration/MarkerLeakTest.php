<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Integration;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use function fclose;
use function file_put_contents;
use function getenv;
use function getmypid;
use function glob;
use function implode;
use function is_array;
use function is_dir;
use function is_resource;
use function is_string;
use function json_decode;
use function mkdir;
use function preg_match;
use function proc_close;
use function proc_open;
use function realpath;
use function rmdir;
use function stream_get_contents;
use function strpos;
use function substr;
use function unlink;
use const GLOB_BRACE;
use const GLOB_ONLYDIR;
use const PHP_BINARY;

final class MarkerLeakTest extends TestCase
{

	private const Root = __DIR__ . '/../..';

	private string $directory;

	protected function setUp(): void
	{
		$this->directory = self::Root . '/var/tests/leak-' . getmypid();
		@mkdir($this->directory, 0777, true);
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
	 * @return iterable<string, array{string, list<string>}>
	 */
	public static function provideRuns(): iterable
	{
		foreach (['header', 'site'] as $mode) {
			yield $mode . ', in workers' => [$mode, []];
			yield $mode . ', in the main process' => [$mode, ['--debug']];
		}
	}

	/**
	 * @param list<string> $options
	 *
	 * @dataProvider provideRuns
	 */
	public function testNoErrorMentionsTheMarkers(string $mode, array $options): void
	{
		$fixtures = glob(self::Root . '/tests/{Unit/*,Integration}/Fixtures', GLOB_BRACE | GLOB_ONLYDIR);
		self::assertNotFalse($fixtures);
		$paths = '';
		foreach ($fixtures as $fixture) {
			$paths .= "\t\t- " . realpath($fixture) . "\n";
		}

		file_put_contents(
			$this->directory . '/phpstan.neon',
			"includes:\n\t- phar://phpstan.phar/conf/bleedingEdge.neon\n\t- ../../../extension.neon\n\n"
			. "parameters:\n\tlevel: max\n\ttmpDir: tmp-$mode\n\treportAnyTypeWideningInVarTag: true\n"
			. "\tpaths:\n$paths\torisai:\n\t\tspaghetti:\n\t\t\theaderPrecedence: $mode\n",
		);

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
		self::assertIsArray($result);
		self::assertSame([], $result['errors'] ?? null, $output);
		$files = $result['files'] ?? null;
		self::assertTrue(is_array($files));
		self::assertNotSame([], $files, 'the fixtures report errors, so the run reached them');

		$leaks = [];
		foreach ($files as $file => $fileResult) {
			self::assertIsArray($fileResult);
			$messages = $fileResult['messages'] ?? [];
			self::assertIsArray($messages);
			foreach ($messages as $message) {
				self::assertIsArray($message);
				$line = $message['line'] ?? 0;
				$text = $message['message'] ?? '';
				$tip = $message['tip'] ?? '';
				self::assertIsInt($line);
				self::assertIsString($text);
				self::assertIsString($tip);
				$text .= ' ' . $tip;
				if (preg_match(
					'~Seed|(?<!Tests\\\\)OriPhpstan\\\\Spaghetti|enterMaybe|leaveMaybe|leaveFlags|orisai\.spaghetti\.(synthetic|include)~',
					$text,
				) === 1) {
					$leaks[] = $file . ':' . $line . ' ' . $text;
				}
			}
		}

		self::assertSame([], $leaks, implode("\n", $leaks));
	}

}
