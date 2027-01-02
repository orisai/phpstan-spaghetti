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
use function str_replace;
use function stream_get_contents;
use function strpos;
use function substr;
use function unlink;
use const PHP_BINARY;

/**
 * A guarded read of an optional input sees its declared type in every position PHPStan's rules check, at level max
 * with implicit mixed checked; an unguarded read stays mixed and possibly undefined.
 */
final class GuardedReadTest extends TestCase
{

	private const Root = __DIR__ . '/../..';

	private string $directory;

	protected function setUp(): void
	{
		$this->directory = TempDirectory::inProject('guarded-read');
		@mkdir($this->directory . '/src', 0777, true);
		file_put_contents(
			$this->directory . '/phpstan.neon',
			"includes:\n\t- " . self::Root . "/extension.neon\n\nparameters:\n\tlevel: max\n\tprojectType: closed\n\ttmpDir: tmp\n"
			. "\tcheckImplicitMixed: true\n\tpaths:\n\t\t- src\n",
		);
		file_put_contents(
			$this->directory . '/src/functions.php',
			"<?php\nfunction takesInt(int \$value): void\n{\n}\n",
		);
		$parts = [
			'echo' => "echo \$v ?? 0;\n",
			'argument' => "echo intdiv(isset(\$v) ? \$v : 0, 2);\n",
			'negated' => "echo intdiv(!isset(\$v) ? 0 : \$v, 2);\n",
			'condition' => "if ((\$v ?? 0) === 'a') {\n\techo 'never';\n}\n",
			'interpolation' => "if (isset(\$v)) {\n\techo \"value \$v\";\n}\n",
			'emptied' => "echo empty(\$v) ? 0 : \$v;\n",
			'parameter' => "takesInt(\$v ?? 0);\n",
			'wrong' => "takesInt(\$v ?? 0);\n",
			'returned' => "return \$v ?? 0;\n",
			'computed' => "if (isset(\$v)) {\n\ttakesInt(\$v + 1);\n}\n",
			'copied' => "\$copy = \$v ?? 0;\ntakesInt(\$copy);\n",
			'unguarded' => "echo \$v;\n",
			'wrongBranch' => "if (isset(\$v)) {\n\techo \"value \$v\";\n}\n",
			'reassigned' => "if (rand(0, 1) === 1) {\n\t\$v = 5;\n}\n\ntakesInt(\$v ?? 0);\n",
		];
		$types = ['wrong' => 'string', 'wrongBranch' => 'list<int>'];
		$page = "<?php\nrequire_once __DIR__ . '/functions.php';\n";
		foreach ($parts as $name => $code) {
			file_put_contents(
				$this->directory . '/src/' . $name . '.php',
				"<?php\n/**\n * @orisai-spaghetti-var-optional " . ($types[$name] ?? 'int') . " \$$name\n */\n"
				. str_replace('$v', '$' . $name, $code),
			);
			$page .= $name === 'returned'
				? "takesInt(include __DIR__ . '/returned.php');\n"
				: "include __DIR__ . '/$name.php';\n";
		}

		file_put_contents($this->directory . '/src/page.php', $page);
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

	public function testAGuardedReadSeesTheDeclaredTypeAndAnUnguardedOneStaysMixed(): void
	{
		self::assertSame([
			'condition.php:5 identical.alwaysFalse Strict comparison using === between int and \'a\' will always evaluate'
				. ' to false.',
			'emptied.php:5 empty.notAllowed Construct empty() is not allowed. Use more strict comparison.',
			'reassigned.php:9 argument.type Parameter #1 $value of function takesInt expects int, mixed given.',
			'unguarded.php:5 echo.nonString Parameter #1 (mixed) of echo cannot be converted to string.',
			'unguarded.php:5 variable.undefined Variable $unguarded might not be defined.',
			'wrong.php:5 argument.type Parameter #1 $value of function takesInt expects int, int|string given.',
			'wrongBranch.php:6 encapsedStringPart.nonString Part $wrongBranch (list<int>) of encapsed string cannot be cast'
				. ' to string.',
		], $this->messages());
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
