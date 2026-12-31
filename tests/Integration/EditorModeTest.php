<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Integration;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\OriPhpstan\Spaghetti\Toolkit\TempDirectory;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function getenv;
use function implode;
use function in_array;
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
use function str_replace;
use function stream_get_contents;
use function strpos;
use function substr;
use function unlink;
use const PHP_BINARY;

/**
 * An edit held by an editor is reported as the same edit saved to the disk, at the file of the project, and leaves
 * nothing behind for the runs after.
 */
final class EditorModeTest extends TestCase
{

	private const Root = __DIR__ . '/../..';

	/** PHPStan resolves `__DIR__` in the copy from the copy's directory. */
	private const OfPhpstan = ['include.fileNotFound', 'includeOnce.fileNotFound'];

	private const ShowPrice = "<?php\nfunction showPrice(): void\n{\n";

	private const Files = [
		'page.php' => "<?php\n\$count = 'five';\ninclude __DIR__ . '/header.php';\necho \$made;\n",
		'header.php' => "<?php\n/** @var int \$count */\necho \$count;\ninclude __DIR__ . '/part.php';\n",
		'part.php' => "<?php\n\$made = 'part';\n",
		'Including.php' => "<?php\ntrait Including\n{\n\tpublic function show(): void\n\t{\n\t\t\$count = 1;\n"
			. "\t\tinclude __DIR__ . '/header.php';\n\t}\n}\n",
		'Shown.php' => "<?php\nfinal class Shown\n{\n\tuse Including;\n}\n",
		'shop.php' => "<?php\n\$currency = 'CZK';\ninclude __DIR__ . '/price.php';\n",
		'price.php' => "<?php\n/** @var string \$currency */\nshowPrice();\n",
		'functions.php' => self::ShowPrice . "\tglobal \$currency;\n\techo \$currency;\n}\n",
	];

	private string $directory;

	protected function setUp(): void
	{
		$this->directory = TempDirectory::inProject('editor-mode');
		@mkdir($this->directory . '/src', 0777, true);
		@mkdir($this->directory . '/editor', 0777, true);
		file_put_contents(
			$this->directory . '/phpstan.neon',
			"includes:\n\t- " . self::Root . "/extension.neon\n\nparameters:\n\tlevel: max\n\ttmpDir: tmp\n\tpaths:\n\t\t- src\n"
			. "\torisai:\n\t\tspaghetti:\n\t\t\tunseenCallsMayRead: true\n",
		);
		foreach (self::Files as $name => $code) {
			file_put_contents($this->directory . '/src/' . $name, $code);
		}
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
	 * @return iterable<string, array{string, string, string}>
	 */
	public static function provideEdits(): iterable
	{
		yield 'the including file' => [
			'page.php',
			"<?php\n\n\$count = [];\ninclude __DIR__ . '/header.php';\necho \$made;\n",
			'page.php:4 orisai.spaghetti.includedVariableType ',
		];

		yield 'an include of a missing file' => [
			'page.php',
			"<?php\ninclude __DIR__ . '/absent.php';\n",
			'page.php:2 orisai.spaghetti.includedFileNotFound ',
		];

		yield 'the header of the included file' => [
			'header.php',
			"<?php\n/** @var string \$count */\necho \$count . \$other;\ninclude __DIR__ . '/part.php';\n",
			'page.php:3 orisai.spaghetti.includedVariableUndefined ',
		];

		yield 'the reads of the included file' => [
			'header.php',
			"<?php\n/** @var int \$count */\ninclude __DIR__ . '/part.php';\n",
			'header.php:2 orisai.spaghetti.headerVariableUnused ',
		];

		yield 'a file two includes deep' => [
			'part.php',
			"<?php\necho \$missing;\n",
			'page.php:3 orisai.spaghetti.includedVariableUndefined ',
		];

		yield 'a trait' => [
			'Including.php',
			"<?php\ntrait Including\n{\n\tpublic function show(): void\n\t{\n"
			. "\t\tinclude __DIR__ . '/header.php';\n\t}\n}\n",
			'orisai.spaghetti.includedVariableUndefined ',
		];

		yield 'a called function including a file' => [
			'functions.php',
			self::ShowPrice . "\tinclude \$_GET['price'];\n}\n",
			'but a function in src/functions.php includes a file, which may read it through global.',
		];

		yield 'a called function using a global by name' => [
			'functions.php',
			self::ShowPrice . "\techo \$GLOBALS[\$_GET['price']];\n}\n",
			'but $GLOBALS in src/functions.php may use it by name.',
		];
	}

	/**
	 * @return iterable<string, array{string, string, string, list<string>}>
	 */
	public static function provideEditsAndRuns(): iterable
	{
		$inMainProcess = [
			'the header of the included file' => true,
			'a trait' => true,
			'a called function using a global by name' => true,
		];
		foreach (self::provideEdits() as $name => $edit) {
			yield $name => [...$edit, isset($inMainProcess[$name]) ? ['--debug'] : []];
		}
	}

	/**
	 * @param list<string> $options
	 *
	 * @dataProvider provideEditsAndRuns
	 */
	public function testAnUnsavedEditIsReportedAsTheSavedOneAndLeavesNothingBehind(
		string $file,
		string $edited,
		string $finding,
		array $options
	): void
	{
		$path = $this->directory . '/src/' . $file;
		$saved = (string) file_get_contents($path);
		$copy = $this->directory . '/editor/unsaved.php';
		$editor = [...$options, '--tmp-file', $copy, '--instead-of', $path];
		$seeded = $this->messages($options);

		file_put_contents($copy, $saved);
		self::assertSame($seeded, $this->messages($editor), 'a copy of the saved file changes nothing');

		file_put_contents($copy, $edited);
		$unsaved = $this->messages($editor);
		self::assertStringContainsString($finding, implode("\n", $unsaved));
		self::assertSame($unsaved, $this->messages($editor), 'the same copy again');
		self::assertSame($saved, file_get_contents($path));

		self::assertSame($seeded, $this->messages($options), 'the run after, its result cache kept');
		unlink($this->directory . '/tmp/resultCache.php');
		self::assertSame($seeded, $this->messages($options), 'the run after, its stores alone kept');

		file_put_contents($path, $edited);
		self::assertSame($this->messages($options), $unsaved);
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
			// PHPStan names the copy itself where the error is in the body of a trait.
			$file = str_replace('/editor/unsaved.php (', '/src/Including.php (', $file);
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
				if (in_array($identifier, self::OfPhpstan, true)) {
					continue;
				}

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
