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

final class ArgumentPassingInvalidationTest extends TestCase
{

	private const Root = __DIR__ . '/../..';

	private string $directory;

	protected function setUp(): void
	{
		$this->directory = TempDirectory::inProject('argument-passing-invalidation');
		@mkdir($this->directory . '/src', 0777, true);
		@mkdir($this->directory . '/lib', 0777, true);
		file_put_contents(
			$this->directory . '/phpstan.neon',
			"includes:\n\t- " . self::Root . "/extension.neon\n\nparameters:\n\tlevel: 0\n\ttmpDir: tmp\n"
			. "\tbootstrapFiles:\n\t\t- autoload.php\n\tpaths:\n\t\t- src\n",
		);
		file_put_contents(
			$this->directory . '/autoload.php',
			"<?php\nspl_autoload_register(static function (string \$class): void {\n"
			. "\tif (\$class === 'Filler' || \$class === 'FillerBody') {\n\t\trequire __DIR__ . '/lib/' . \$class . '.php';\n\t}\n});\n",
		);
		file_put_contents($this->directory . '/lib/Filler.php', "<?php\nfinal class Filler\n{\n\tuse FillerBody;\n}\n");
		file_put_contents($this->directory . '/src/part.php', "<?php\n\$result = 1;\n");
		file_put_contents(
			$this->directory . '/src/page.php',
			"<?php\n\$title = 'x';\ninclude __DIR__ . '/part.php';\nFiller::fill(\$result);\necho \$result;\n",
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

	public function testEditingHowACalleeTakesOrReadsAnArgumentReanalysesTheCaller(): void
	{
		$reported = [
			'page.php:3 orisai.spaghetti.variableDefinedByInclude Variable $result read after the include is defined only by'
			. ' included file src/part.php.',
		];
		$this->writeCallee('&$value', '$value = 1;');
		self::assertSame([], $this->messages(), 'cold: the callee writes it');
		self::assertSame([], $this->messages(), 'warm');

		$this->writeCallee('$value', '');
		self::assertSame($reported, $this->messages(), 'the callee takes it by value');

		$this->writeCallee('&$value', '$value = 1;');
		self::assertSame([], $this->messages(), 'by reference again');

		$this->writeCallee('&$value', '$value .= \'x\';');
		self::assertSame($reported, $this->messages(), 'the callee reads it');

		$this->writeCallee('&$value', '$value = 1;');
		self::assertSame([], $this->messages(), 'the callee writes it again');
	}

	private function writeCallee(string $parameter, string $body): void
	{
		file_put_contents(
			$this->directory . '/lib/FillerBody.php',
			"<?php\ntrait FillerBody\n{\n\tpublic static function fill(" . $parameter . "): void\n\t{\n\t\t" . $body
			. "\n\t}\n}\n",
		);
	}

	/**
	 * @return list<string>
	 */
	private function messages(): array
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
