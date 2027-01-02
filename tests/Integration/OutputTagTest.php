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
 * PHPStan's PHPDoc parser takes the package's tags for generic tags; it reports only unknown tags of its own prefix,
 * which the package does not read.
 */
final class OutputTagTest extends TestCase
{

	private const Root = __DIR__ . '/../..';

	private string $directory;

	protected function setUp(): void
	{
		$this->directory = TempDirectory::inProject('output-tag');
		@mkdir($this->directory . '/src', 0777, true);
		file_put_contents(
			$this->directory . '/phpstan.neon',
			"includes:\n\t- " . self::Root . "/extension.neon\n\nparameters:\n"
				. "\tlevel: max\n\tprojectType: closed\n\ttmpDir: tmp\n\tpaths:\n\t\t- src\n",
		);
		file_put_contents(
			$this->directory . '/src/page.php',
			"<?php\n\$count = 1;\ninclude __DIR__ . '/part.php';\ninclude __DIR__ . '/kept.php';\n"
			. "echo \$title, \$label, \$kept;\ninclude __DIR__ . '/optional.php';\n",
		);
		file_put_contents(
			$this->directory . '/src/part.php',
			"<?php\n/**\n * @var int \$count\n * @orisai-spaghetti-var-out non-empty-string \$title\n"
			. " * @orisai-spaghetti-var-out string \$label\n */\n"
			. "\$title = 'T' . \$count;\n\$label = \$title;\n/** @orisai-spaghetti-var-out int \$other */\n\$other = 1;\n",
		);
		file_put_contents(
			$this->directory . '/src/kept.php',
			"<?php\n/** @orisai-spaghetti-var-out int \$kept */\n\$kept = 1;\n",
		);
		file_put_contents(
			$this->directory . '/src/optional.php',
			"<?php\n/**\n * @orisai-spaghetti-var-optional int \$first\n * @orisai-spaghetti-var-optional int \$second\n */\n"
			. "if (!isset(\$first)) { \$first = 0; }\nif (!isset(\$second)) { \$second = 0; }\necho \$first + \$second;\n"
			. "/** @orisai-spaghetti-var-optional int \$other */\n\$other = 1;\n",
		);
		file_put_contents(
			$this->directory . '/src/foreign.php',
			"<?php\n/**\n * @phpstan-var-out int \$foreign\n * @var-out int \$foreign\n */\n\$foreign = 1;\necho \$foreign;\n",
		);
		file_put_contents(
			$this->directory . '/src/entry.php',
			"<?php\n/** @orisai-spaghetti-var-out int \$entry */\n\$entry = 1;\necho \$entry;\n",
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

	public function testThePackagesTagsGiveNoPhpDocFindingAndAMisplacedOneIsReportedOnceByThePackage(): void
	{
		self::assertSame([
			'foreign.php:3 phpDoc.phpstanTag Unknown PHPDoc tag: @phpstan-var-out',
			'optional.php:9 orisai.spaghetti.optionalTagNotInHeader PHPDoc tag @orisai-spaghetti-var-optional is only read'
				. ' in the file\'s header doc block; here it is ignored.',
			'part.php:9 orisai.spaghetti.outputTagNotInHeader PHPDoc tag @orisai-spaghetti-var-out is only read in the'
				. ' file\'s header doc block; here it is ignored.',
		], $this->messages([]));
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
					(int) strpos($file, '/src/') + 5,
				) . ':' . $line . ' ' . $identifier . ' ' . $text;
			}
		}

		sort($messages);

		return $messages;
	}

}
