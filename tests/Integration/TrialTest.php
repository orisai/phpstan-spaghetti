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
use function realpath;
use function rmdir;
use function sort;
use function stream_get_contents;
use function strpos;
use function substr;
use function unlink;
use const PHP_BINARY;

final class TrialTest extends TestCase
{

	private const Root = __DIR__ . '/../..';

	private string $directory;

	protected function setUp(): void
	{
		$this->directory = TempDirectory::inProject('trial');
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
	 * @return iterable<string, array{list<string>}>
	 */
	public static function provideRuns(): iterable
	{
		yield 'in workers' => [[]];
		yield 'in the main process' => [['--debug']];
	}

	/**
	 * An application of the shape of the trial on a large application: namespaced classes imported by scripts after
	 * a leading require, a header in a file included by two pages, inline PHPDocs on forwarded variables, a header tag
	 * the file never reads.
	 *
	 * @param list<string> $options
	 *
	 * @dataProvider provideRuns
	 */
	public function testOnlyFindingsADeveloperAgreesWith(array $options): void
	{
		file_put_contents(
			$this->directory . '/phpstan.neon',
			"includes:\n\t- phar://phpstan.phar/conf/bleedingEdge.neon\n\t- " . self::Root . "/extension.neon\n\n"
			. "parameters:\n\tlevel: max\n\ttmpDir: tmp\n"
			. "\tpaths:\n\t\t- " . self::Root . "/tests/Integration/Fixtures/Trial\n",
		);

		self::assertSame(
			[
				// Results of a part included after the script's own variables, read after it: not a bootstrap include.
				'content/orders.php:11 orisai.spaghetti.variableDefinedByInclude Variable $count read after the include is'
				. ' defined only by included file ' . realpath(
					self::Root,
				) . '/tests/Integration/Fixtures/Trial/content/orders_list.php.',
				'content/orders.php:11 orisai.spaghetti.variableDefinedByInclude Variable $sorted read after the include is'
				. ' defined only by included file ' . realpath(
					self::Root,
				) . '/tests/Integration/Fixtures/Trial/content/orders_list.php.',
				// A header tag copied from another script: the file never reads it, the include site still has to pass it.
				'content/orders.php:13 orisai.spaghetti.includedVariableUndefined Variable $title of included file'
				. ' ' . realpath(
					self::Root,
				) . '/tests/Integration/Fixtures/Trial/content/orders_header.php is not defined.',
				// (b) A variable the included file wrote, read by the includer after the include with a general @var.
				'content/orders.php:15 varTag.type PHPDoc tag @var with type list<int> is not subtype of type array{3, 1}.',
				'content/orders_header.php:5 orisai.spaghetti.headerVariableUnused Variable $title declared by the file header is never read'
				. ' by the file or the files it includes.',
				// Every include site defines it (closed scope); treatPhpDocTypesAsCertain: false silences it.
				'content/orders_list.php:10 isset.variable Variable $site_id in isset() always exists and is not nullable.',
				// (b) A variable no header declares, forwarded with the exact array the include site built. (a) A variable
				// the header declares has the declared type inside the file, so orders_header.php's inline @var is quiet.
				'content/orders_list.php:9 varTag.type PHPDoc tag @var with type list<int> is not subtype of type array{101, 202, 303}.',
			],
			$this->messages($options),
		);
	}

	/**
	 * @param list<string> $options
	 * @return list<string>
	 */
	private function messages(array $options): array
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

		$messages = [];
		foreach ($files as $file => $fileResult) {
			self::assertIsString($file);
			self::assertIsArray($fileResult);
			$fileMessages = $fileResult['messages'] ?? [];
			self::assertIsArray($fileMessages);
			foreach ($fileMessages as $message) {
				self::assertIsArray($message);
				$line = $message['line'] ?? 0;
				$identifier = $message['identifier'] ?? '';
				$text = $message['message'] ?? '';
				self::assertIsInt($line);
				self::assertIsString($identifier);
				self::assertIsString($text);
				$messages[] = substr(
					$file,
					(int) strpos($file, '/Trial/') + 7,
				) . ':' . $line . ' ' . $identifier . ' ' . $text;
			}
		}

		sort($messages);

		return $messages;
	}

}
