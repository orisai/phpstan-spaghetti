<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Integration;

use Nette\Utils\FileSystem;
use PHPUnit\Framework\TestCase;
use Tests\OriPhpstan\Spaghetti\Toolkit\TempDirectory;
use function array_map;
use function explode;
use function fclose;
use function file_put_contents;
use function getenv;
use function is_resource;
use function is_string;
use function mkdir;
use function preg_match;
use function proc_close;
use function proc_open;
use function sort;
use function stream_get_contents;
use function strlen;
use function strpos;
use function substr;
use function trim;
use const PHP_BINARY;

/**
 * Names, strings and paths that are not valid UTF-8, as in sources of an older encoding, give the same findings with
 * any number of processes, first run or warm.
 */
final class SentTextTest extends TestCase
{

	private const Root = __DIR__ . '/../..';

	private const Outside = ' is outside the analysed paths: what it does is not followed.';

	private const Expected = 'declared as output by the file header expects ';

	private string $directory;

	private string $errorOutput = '';

	protected function setUp(): void
	{
		parent::setUp();
		$this->directory = TempDirectory::inProject('sent-text');
		mkdir($this->directory . '/src', 0777, true);
		mkdir($this->directory . '/lib', 0777, true);
		file_put_contents(
			$this->directory . '/phpstan.neon',
			"includes:\n\t- " . self::Root . "/extension.neon\n\nparameters:\n\tlevel: 5\n\ttmpDir: tmp\n\tpaths:\n\t\t- src\n"
			. "\tparallel:\n\t\tjobSize: 1\n\t\tminimumNumberOfJobsPerProcess: 1\n\t\tmaximumNumberOfProcesses: 2\n",
		);
	}

	protected function tearDown(): void
	{
		FileSystem::delete($this->directory);
		parent::tearDown();
	}

	/**
	 * @return iterable<string, array{array<string, string>, list<string>}>
	 */
	public static function provideFindings(): iterable
	{
		$type = "'a', 'a\\xE8' given at the end of the file, written ";

		yield 'the type a file assigns' => [
			['a.php' => "/** @orisai-spaghetti-var-out 'a' \$x */\n\$x = 'a\xE8';\necho 1;\n"],
			['a.php:3:Variable $x ' . self::Expected . $type . 'here.'],
		];

		yield 'the type an included file assigns' => [
			[
				'a.php' => "/** @orisai-spaghetti-var-out 'a' \$x */\ninclude __DIR__ . '/b.php';\necho 1;\n",
				'b.php' => "\$x = 'a\xE8';\n",
			],
			['a.php:3:Variable $x ' . self::Expected . $type . 'by included file src/b.php.'],
		];

		yield 'two names differing in the byte' => [
			[
				'a.php' => "/**\n * @orisai-spaghetti-var-out int \$x\n * @orisai-spaghetti-var-out int \$x\xE8\n */\n"
					. "\$x = 1;\n\$x\xE8 = 'text';\necho 1;\n",
			],
			['a.php:7:Variable $x\xE8 ' . self::Expected . 'int, string given at the end of the file, written here.'],
		];

		yield 'the class a try catches' => [
			[
				'a.php' => "/** @orisai-spaghetti-var-out int \$x */\ntry {\n\tif (rand(0, 1) === 1) {\n\t\tthrow new F\xE8();\n\t}\n"
					. "} catch (E\xE8 \$e) {\n}\n\$x = 1;\n",
				'b.php' => "class E\xE8 extends \\Exception {}\nclass F\xE8 extends E\xE8 {}\n",
			],
			[],
		];

		yield 'an included path' => [
			['a.php' => "include __DIR__ . '/no\xE8.php';\ninclude __DIR__ . '/../lib/a\xE8.php';\n"],
			[
				'a.php:2:Included file no\xE8.php does not exist.',
				'a.php:3:Included file lib/a\xE8.php' . self::Outside,
			],
		];
	}

	/**
	 * @param array<string, string> $files
	 * @param list<string> $expected
	 *
	 * @dataProvider provideFindings
	 */
	public function testTheFindingsAreTheSameFromWorkersAndTheMainProcess(array $files, array $expected): void
	{
		$includes = '';
		foreach ($files as $file => $code) {
			file_put_contents($this->directory . '/src/' . $file, "<?php\n" . $code);
			$includes .= "include __DIR__ . '/" . $file . "';\n";
		}

		file_put_contents($this->directory . '/src/page.php', "<?php\n" . $includes . "echo \$x ?? null;\n");
		file_put_contents(
			$this->directory . "/lib/a\xE8.php",
			"<?php\n/** @orisai-spaghetti-var-out int \$x */\n\$x = 1;\n",
		);

		self::assertSame($expected, $this->findings(['--debug']), 'in the main process');
		// The first run kept its result: without it the workers analyse the files.
		FileSystem::delete($this->directory . '/tmp');
		self::assertSame($expected, $this->findings([]), 'in workers');
		self::assertStringContainsString('Result cache not used', $this->errorOutput);
		self::assertSame($expected, $this->findings([]), 'warm');
		self::assertStringContainsString(' 0 files will be reanalysed.', $this->errorOutput);
	}

	public function testAnEditOfAFileWhosePathDiffersFromAnotherInTheByteIsSeen(): void
	{
		$header = static fn (string $type): string => "<?php\n/** @orisai-spaghetti-var-out " . $type . " \$x */\n\$x = 1;\n";
		file_put_contents($this->directory . '/lib/a.php', $header('int'));
		file_put_contents($this->directory . "/lib/a\xE8.php", $header('int'));
		file_put_contents(
			$this->directory . '/src/a.php',
			"<?php\ninclude __DIR__ . '/../lib/a.php';\ninclude __DIR__ . '/../lib/a\xE8.php';\n\\PHPStan\\dumpType(\$x);\n",
		);
		self::assertContains('a.php:4:Dumped type: int', $this->findings([]));

		file_put_contents($this->directory . "/lib/a\xE8.php", $header('string'));

		self::assertContains('a.php:4:Dumped type: string', $this->findings([]));
	}

	/**
	 * @param list<string> $options
	 * @return list<string>
	 */
	private function findings(array $options): array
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
				'--error-format=raw',
				'-vvv',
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
		$this->errorOutput = (string) stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);
		proc_close($process);
		self::assertStringNotContainsString('Internal error', $output . $this->errorOutput);

		$source = $this->directory . '/src/';
		$findings = [];
		foreach (array_map(static fn (string $line): string => trim($line), explode("\n", $output)) as $line) {
			if (
				strpos($line, $source) === 0
				&& preg_match('~^(.+:\d+:.+) \[identifier=(?:orisai\.|phpstan\.dumpType)~', $line, $match) === 1
			) {
				$findings[] = substr($match[1], strlen($source));
			}
		}

		sort($findings);

		return $findings;
	}

}
