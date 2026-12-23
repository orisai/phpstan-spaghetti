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
use function sprintf;
use function stream_get_contents;
use function strpos;
use function substr;
use function unlink;
use const PHP_BINARY;

final class HeaderInvalidationTest extends TestCase
{

	private const Root = __DIR__ . '/../..';

	private const Unused = [
		'header.php:2 orisai.spaghetti.headerVariableUnused Variable $count declared by the file header is never read by the file'
		. ' or the files it includes.',
	];

	private const Mismatch = [
		'page.php:3 orisai.spaghetti.includedVariableType Variable $count of included file src/header.php expects int, string given.',
	];

	private string $directory;

	protected function setUp(): void
	{
		$this->directory = TempDirectory::inProject('header-invalidation');
		@mkdir($this->directory . '/src', 0777, true);
		file_put_contents(
			$this->directory . '/phpstan.neon',
			"includes:\n\t- " . self::Root . "/extension.neon\n\nparameters:\n\tlevel: max\n\ttmpDir: tmp\n\tpaths:\n\t\t- src\n",
		);
		file_put_contents(
			$this->directory . '/src/page.php',
			"<?php\n\$count = 'five';\ninclude __DIR__ . '/header.php';\n",
		);
		file_put_contents($this->directory . '/src/other.php', "<?php\necho 'other';\n");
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
	public function testEditingTheHeaderReanalysesTheIncluder(array $options): void
	{
		$mismatch = [
			'page.php:3 orisai.spaghetti.includedVariableType Variable $count of included file src/header.php expects int, string given.',
		];
		$this->writeHeader('int');
		self::assertSame($mismatch, $this->messages($options), 'cold');
		self::assertSame($mismatch, $this->messages($options), 'warm');

		$this->writeHeader('string');
		self::assertSame([], $this->messages($options), 'the header accepts the site');

		$this->writeHeader('int');
		self::assertSame($mismatch, $this->messages($options), 'the header narrowed again');
	}

	/**
	 * @param list<string> $options
	 *
	 * @dataProvider provideRuns
	 */
	public function testAFileStartingToDefineTheVariableItPassesOnMovesTheFindingToIt(array $options): void
	{
		$files = [
			'header.php' => "<?php\ninclude __DIR__ . '/value.php';\ninclude __DIR__ . '/needs.php';\n",
			'needs.php' => "<?php\nvar_dump(\$count);\n",
			'page.php' => "<?php\ninclude __DIR__ . '/header.php';\n",
		];
		foreach ($files as $name => $code) {
			file_put_contents($this->directory . '/src/' . $name, $code);
		}

		$inFile = 'needs.php:2 variable.undefined Variable $count might not be defined.';
		$atPage = [
			$inFile,
			'page.php:2 orisai.spaghetti.includedVariableUndefined Included file src/header.php reads $count, which is not defined here.',
		];
		file_put_contents($this->directory . '/src/value.php', "<?php\necho isset(\$other);\n");
		self::assertSame($atPage, $this->messages($options), 'no file defines it');

		file_put_contents($this->directory . '/src/value.php', "<?php\nif (rand(0, 1) === 1) {\n\t\$count = 1;\n}\n");
		self::assertSame([
			'header.php:3 orisai.spaghetti.includedVariablePossiblyUndefined Included file src/needs.php reads $count, which'
			. ' might not be defined here.',
			$inFile,
		], $this->messages($options), 'the including file defines it by an include');

		file_put_contents($this->directory . '/src/value.php', "<?php\necho isset(\$other);\n");
		self::assertSame($atPage, $this->messages($options), 'no file defines it again');
	}

	/**
	 * @param list<string> $options
	 *
	 * @dataProvider provideRuns
	 */
	public function testTheLevelReportingNoPossiblyUndefinedVariableKeepsTheFindingAtTheSite(array $options): void
	{
		file_put_contents(
			$this->directory . '/src/header.php',
			"<?php\nif (rand(0, 1) === 1) {\n\t\$total = 1;\n}\n\nvar_dump(\$total);\n",
		);
		$inFile = ['header.php:6 variable.undefined Variable $total might not be defined.'];
		$atSite = [
			'page.php:3 orisai.spaghetti.includedVariablePossiblyUndefined Included file src/header.php reads $total, which might'
			. ' not be defined here.',
		];
		self::assertSame($inFile, $this->messages($options), 'level max');
		self::assertSame($atSite, $this->messages([...$options, '--level=0']), 'level 0');
		self::assertSame($inFile, $this->messages($options), 'level max again');
	}

	/**
	 * @param list<string> $options
	 *
	 * @dataProvider provideRuns
	 */
	public function testTheFirstReadOfAHeaderVariableInAFileItIncludesDropsTheUnusedFinding(array $options): void
	{
		file_put_contents(
			$this->directory . '/src/header.php',
			"<?php\n/** @var int \$count */\ninclude __DIR__ . '/part.php';\n",
		);
		file_put_contents($this->directory . '/src/part.php', "<?php\necho 'part';\n");
		self::assertSame([...self::Unused, ...self::Mismatch], $this->messages($options), 'cold');
		self::assertSame([...self::Unused, ...self::Mismatch], $this->messages($options), 'warm');

		file_put_contents($this->directory . '/src/part.php', "<?php\necho \$count;\n");
		self::assertSame(self::Mismatch, $this->messages($options), 'a file the header file includes reads it');

		file_put_contents($this->directory . '/src/part.php', "<?php\n\$count = 1;\n");
		self::assertSame([...self::Unused, ...self::Mismatch], $this->messages($options), 'it only writes it');

		file_put_contents(
			$this->directory . '/src/header.php',
			"<?php\n/** @var int \$count */\ninclude __DIR__ . '/part.php';\necho \"\$count\";\n",
		);
		self::assertSame(self::Mismatch, $this->messages($options), 'the header file reads it');
	}

	/**
	 * @param list<string> $options
	 *
	 * @dataProvider provideRuns
	 */
	public function testAnIncludeInAFunctionTwoIncludesDeepReanalysesTheHeader(array $options): void
	{
		file_put_contents(
			$this->directory . '/src/header.php',
			"<?php\n/** @var int \$count */\ninclude __DIR__ . '/part.php';\n",
		);
		$part = "<?php\nfunction load(string \$file): void\n{\n\tinclude %s;\n}\n";
		$opaque = [
			'header.php:2 orisai.spaghetti.headerVariableReadsOpaque Variable $count declared by the file header is not read by'
			. ' the known code, but the include in src/part.php on line 4 cannot be resolved to a file, which may read it'
			. ' through global.',
		];
		$notDiscoverable = [
			'part.php:4 orisai.spaghetti.includeNotDiscoverable Path of the included file cannot be resolved to specific files.',
		];
		file_put_contents($this->directory . '/src/part.php', sprintf($part, '$file'));
		self::assertSame([...$opaque, ...self::Mismatch, ...$notDiscoverable], $this->messages($options), 'cold');
		self::assertSame([...$opaque, ...self::Mismatch, ...$notDiscoverable], $this->messages($options), 'warm');

		file_put_contents($this->directory . '/src/part.php', sprintf($part, "__DIR__ . '/other.php'"));
		self::assertSame([...self::Unused, ...self::Mismatch], $this->messages($options), 'the include is resolved');

		file_put_contents($this->directory . '/src/other.php', "<?php\nglobal \$count;\necho 'other', \$count;\n");
		self::assertNotContains(self::Unused[0], $this->messages($options), 'the file it includes reads the global');
	}

	/**
	 * @param list<string> $options
	 *
	 * @dataProvider provideRuns
	 */
	public function testAReadByNameTwoIncludesDeepReanalysesTheHeader(array $options): void
	{
		file_put_contents(
			$this->directory . '/src/header.php',
			"<?php\n/** @var int \$count */\ninclude __DIR__ . '/part.php';\n",
		);
		file_put_contents($this->directory . '/src/part.php', "<?php\ninclude __DIR__ . '/other.php';\n");
		$opaque = 'header.php:2 orisai.spaghetti.headerVariableReadsOpaque Variable $count declared by the file header is'
			. ' not read by the known code, but %s.';
		self::assertSame([...self::Unused, ...self::Mismatch], $this->messages($options), 'cold');

		file_put_contents($this->directory . '/src/other.php', "<?php\necho count(get_defined_vars());\n");
		$byName = sprintf($opaque, 'get_defined_vars() in src/other.php on line 2 may use it by name');
		self::assertSame([$byName, ...self::Mismatch], $this->messages($options), 'a read by name is added');
		self::assertSame([$byName, ...self::Mismatch], $this->messages($options), 'warm');

		file_put_contents($this->directory . '/src/other.php', "<?php\n\necho count(get_defined_vars());\n");
		$moved = sprintf($opaque, 'get_defined_vars() in src/other.php on line 3 may use it by name');
		self::assertSame([$moved, ...self::Mismatch], $this->messages($options), 'it moved a line down');

		file_put_contents($this->directory . '/src/other.php', "<?php\ninclude \$_SERVER['FILE'];\n");
		$include = sprintf(
			$opaque,
			'the include in src/other.php on line 2 cannot be resolved to a file, which may read it',
		);
		self::assertContains($include, $this->messages($options), 'an unresolved include instead');

		file_put_contents($this->directory . '/src/other.php', "<?php\necho 'other';\n");
		self::assertSame([...self::Unused, ...self::Mismatch], $this->messages($options), 'neither is left');
	}

	/**
	 * @param list<string> $options
	 *
	 * @dataProvider provideRuns
	 */
	public function testTheNameOfAReadByNameReanalysesTheHeader(array $options): void
	{
		$own = "<?php\n/** @var int \$count */\ninclude __DIR__ . '/part.php';\n\$name = '%s';\nvar_dump(\$GLOBALS[\$name]);\n";
		file_put_contents($this->directory . '/src/part.php', "<?php\ninclude __DIR__ . '/other.php';\n");
		file_put_contents($this->directory . '/src/header.php', sprintf($own, 'count'));
		self::assertSame(self::Mismatch, $this->messages($options), 'the name is the variable');
		self::assertSame(self::Mismatch, $this->messages($options), 'warm');

		file_put_contents($this->directory . '/src/header.php', sprintf($own, 'other'));
		self::assertSame([...self::Unused, ...self::Mismatch], $this->messages($options), 'the name is another');

		$deep = "<?php\n\$key = '%s';\nvar_dump(\$GLOBALS[\$key]);\n";
		file_put_contents($this->directory . '/src/other.php', sprintf($deep, 'count'));
		self::assertSame(self::Mismatch, $this->messages($options), 'a file two includes deep reads it');

		file_put_contents($this->directory . '/src/other.php', sprintf($deep, 'other'));
		self::assertSame([...self::Unused, ...self::Mismatch], $this->messages($options), 'it reads another');

		file_put_contents($this->directory . '/src/other.php', sprintf($deep, 'count'));
		self::assertSame(self::Mismatch, $this->messages($options), 'it reads it again');
	}

	/**
	 * @param list<string> $options
	 *
	 * @dataProvider provideRuns
	 */
	public function testTheNameTheIncluderPassesReanalysesTheHeader(array $options): void
	{
		$page = "<?php\n\$count = 5;\n\$key = '%s';\ninclude __DIR__ . '/header.php';\n";
		file_put_contents(
			$this->directory . '/src/header.php',
			"<?php\n/** @var int \$count */\necho 'part';\nvar_dump(\$GLOBALS[\$key]);\n",
		);
		file_put_contents($this->directory . '/src/page.php', sprintf($page, 'count'));
		self::assertSame([], $this->messages($options), 'the name is the variable');

		file_put_contents($this->directory . '/src/page.php', sprintf($page, 'other'));
		self::assertSame(self::Unused, $this->messages($options), 'the name is another');

		file_put_contents($this->directory . '/src/page.php', sprintf($page, 'count'));
		self::assertSame([], $this->messages($options), 'the name is the variable again');
	}

	/**
	 * @param list<string> $options
	 *
	 * @dataProvider provideRuns
	 */
	public function testAWriteByNameInAnIncludedFileReanalysesTheSitesAfterIt(array $options): void
	{
		file_put_contents($this->directory . '/src/header.php', "<?php\nvar_dump(\$count);\n");
		file_put_contents(
			$this->directory . '/src/page.php',
			"<?php\ninclude __DIR__ . '/other.php';\ninclude __DIR__ . '/header.php';\n",
		);
		$inFile = 'header.php:2 variable.undefined Variable $count might not be defined.';
		$certain = [
			$inFile,
			'page.php:3 orisai.spaghetti.includedVariableUndefined Included file src/header.php reads $count, which is not'
			. ' defined here.',
		];
		$possible = [
			$inFile,
			'page.php:3 orisai.spaghetti.includedVariablePossiblyUndefined Included file src/header.php reads $count, which'
			. ' might not be defined here.',
		];
		self::assertSame($certain, $this->messages($options), 'nothing is written by name');

		file_put_contents($this->directory . '/src/other.php', "<?php\nextract(\$_GET);\n");
		self::assertSame($possible, $this->messages($options), 'any variable may be');

		file_put_contents($this->directory . '/src/other.php', "<?php\nextract(['other' => 1]);\n");
		self::assertSame($certain, $this->messages($options), 'another variable is');
	}

	/**
	 * @param list<string> $options
	 *
	 * @dataProvider provideRuns
	 */
	public function testAnAssignmentMovedBeforeEveryReadOfAHeaderVariableGivesTheUnusedFinding(array $options): void
	{
		file_put_contents($this->directory . '/src/part.php', "<?php\necho \$count;\n");
		$this->writeBody("echo \$count;\n\$count = 1;\ninclude __DIR__ . '/part.php';\n");
		self::assertSame(self::Mismatch, $this->messages($options), 'cold');
		self::assertSame(self::Mismatch, $this->messages($options), 'warm');

		$this->writeBody("\$count = 1;\necho \$count;\ninclude __DIR__ . '/part.php';\n");
		self::assertSame([...self::Unused, ...self::Mismatch], $this->messages($options), 'assigned before every read');

		$this->writeBody("include __DIR__ . '/part.php';\n\$count = 1;\necho \$count;\n");
		self::assertSame(self::Mismatch, $this->messages($options), 'a file included before the assignment reads it');

		$this->writeBody("\$count = 1;\necho \$count;\ninclude __DIR__ . '/part.php';\n");
		self::assertSame(
			[...self::Unused, ...self::Mismatch],
			$this->messages($options),
			'assigned before every read again',
		);
	}

	/**
	 * @param list<string> $options
	 *
	 * @dataProvider provideRuns
	 */
	public function testEditingTheOutputsReanalysesTheIncluder(array $options): void
	{
		file_put_contents(
			$this->directory . '/src/reader.php',
			"<?php\ninclude __DIR__ . '/out.php';\necho \$extra;\n",
		);
		$undeclared = [
			'reader.php:2 orisai.spaghetti.undeclaredIncludeOutput Variable $extra read after the include is defined by included'
			. ' file src/out.php, which does not declare it as an output.',
		];
		$this->writeHeader('string');
		$this->writeOutputs('/** @orisai-spaghetti-var-out int $n */');
		self::assertSame($undeclared, $this->messages($options), 'cold');
		self::assertSame($undeclared, $this->messages($options), 'warm');

		$this->writeOutputs("/**\n * @orisai-spaghetti-var-out int \$n\n * @orisai-spaghetti-var-out int \$extra\n */");
		self::assertSame([], $this->messages($options), 'the output is declared');

		$this->writeOutputs('/** @orisai-spaghetti-var-out int $n */');
		self::assertSame($undeclared, $this->messages($options), 'undeclared again');
	}

	/**
	 * @param list<string> $options
	 *
	 * @dataProvider provideRuns
	 */
	public function testEditingWhatAnIncludedFileWritesChangesTheIncludersAttribution(array $options): void
	{
		file_put_contents($this->directory . '/src/page.php', "<?php\ninclude __DIR__ . '/row.php';\n");
		file_put_contents(
			$this->directory . '/src/row.php',
			"<?php\n/** @orisai-spaghetti-var-out int \$row */\n\$row = rand(0, 1) === 1 ? 1 : null;\ninclude __DIR__ . '/part.php';\n",
		);
		$possibly = [
			'row.php:3 orisai.spaghetti.headerOutputType Variable $row declared as output by the file header expects int,'
			. ' int|null given at the end of the file, written here.',
			'row.php:4 orisai.spaghetti.headerOutputType Variable $row declared as output by the file header expects int,'
			. ' int|null given at the end of the file, written by included file src/part.php on line 3.',
		];
		$certainly = [
			'row.php:4 orisai.spaghetti.headerOutputType Variable $row declared as output by the file header expects int,'
			. ' null given at the end of the file, written by included file src/part.php on line 2.',
		];
		file_put_contents($this->directory . '/src/part.php', "<?php\nif (rand(0, 1) === 1) {\n\t\$row = 2;\n}\n");
		self::assertSame($possibly, $this->messages($options), 'cold');
		self::assertSame($possibly, $this->messages($options), 'warm');

		file_put_contents($this->directory . '/src/part.php', "<?php\n\$row = null;\n");
		self::assertSame($certainly, $this->messages($options), 'the include writes it on every path');

		file_put_contents($this->directory . '/src/part.php', "<?php\nif (rand(0, 1) === 1) {\n\t\$row = 2;\n}\n");
		self::assertSame($possibly, $this->messages($options), 'possibly again');
	}

	/**
	 * @param list<string> $options
	 *
	 * @dataProvider provideRuns
	 */
	public function testDeclaringTheInputTwoIncludesDeepReanalysesTheFileIncludingTheDefinition(array $options): void
	{
		file_put_contents(
			$this->directory . '/src/page.php',
			"<?php\n\$title = 1;\ninclude __DIR__ . '/define.php';\ninclude __DIR__ . '/through.php';\n",
		);
		file_put_contents($this->directory . '/src/define.php', "<?php\n\$i = 1;\n");
		file_put_contents($this->directory . '/src/through.php', "<?php\ninclude __DIR__ . '/nested.php';\n");
		$defined = [
			'page.php:3 orisai.spaghetti.variableDefinedByInclude Variable $i read after the include is defined only by'
			. ' included file src/define.php.',
		];
		file_put_contents($this->directory . '/src/nested.php', "<?php\n\$i++;\n");
		self::assertSame($defined, $this->messages($options), 'cold');
		self::assertSame($defined, $this->messages($options), 'warm');

		file_put_contents($this->directory . '/src/nested.php', "<?php\n/** @var int \$i */\n\$i++;\n");
		self::assertSame([], $this->messages($options), 'the reading file declares it');

		file_put_contents($this->directory . '/src/nested.php', "<?php\n\$i++;\n");
		self::assertSame($defined, $this->messages($options), 'undeclared again');
	}

	private function writeOutputs(string $doc): void
	{
		file_put_contents($this->directory . '/src/out.php', "<?php\n" . $doc . "\n\$n = 1;\n\$extra = 2;\n");
	}

	private function writeBody(string $body): void
	{
		file_put_contents(
			$this->directory . '/src/header.php',
			"<?php\n/** @var int \$count */\necho 'header';\n" . $body,
		);
	}

	private function writeHeader(string $type): void
	{
		file_put_contents(
			$this->directory . '/src/header.php',
			"<?php\n/** @var $type \$count */\necho \$count;\n",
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
					(int) strpos($file, '/src/') + 5,
				) . ':' . $line . ' ' . $identifier . ' ' . $text;
			}
		}

		sort($messages);

		return $messages;
	}

}
