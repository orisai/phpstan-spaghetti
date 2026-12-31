<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Integration;

use Nette\Utils\FileSystem;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\OriPhpstan\Spaghetti\Toolkit\TempDirectory;
use function array_filter;
use function array_values;
use function chmod;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function getenv;
use function in_array;
use function is_array;
use function is_dir;
use function is_readable;
use function is_resource;
use function is_string;
use function json_decode;
use function mkdir;
use function proc_close;
use function proc_open;
use function rmdir;
use function sort;
use function str_repeat;
use function str_replace;
use function stream_get_contents;
use function strpos;
use function strrpos;
use function substr;
use function symlink;
use function unlink;
use const PHP_BINARY;

/**
 * Which files are outside the analysed paths: what PHPStan's analyse file finder does not give for paths, run as a
 * project runs it.
 */
final class NotAnalysedFilesTest extends TestCase
{

	private const Root = __DIR__ . '/../..';

	private const Message = ' is outside the analysed paths: what it does is not followed.';

	private const ExcludedMessage = ' is excluded from the analysis: what it does is not followed.';

	private const NotAnalysed = [
		'orisai.spaghetti.includedFileExcluded',
		'orisai.spaghetti.includedFileNotAnalysed',
	];

	private const Header = ['orisai.spaghetti.headerVariableUnused', 'orisai.spaghetti.headerVariableReadsOpaque'];

	private const Unused = 'part.php:2 Variable $count declared by the file header is never read by the file or the files it'
		. ' includes.';

	private string $directory;

	private string $errorOutput = '';

	/** @var list<string> */
	private array $tips = [];

	protected function setUp(): void
	{
		$this->directory = TempDirectory::inProject('not-analysed');
		foreach (['src/excluded', 'scanned', 'vendor/lib'] as $directory) {
			@mkdir($this->directory . '/' . $directory, 0777, true);
		}

		file_put_contents(
			$this->directory . '/phpstan.neon',
			"includes:\n\t- " . self::Root . "/extension.neon\n\nparameters:\n\tlevel: max\n\ttmpDir: tmp\n\tpaths:\n\t\t- src\n"
			. "\texcludePaths:\n\t\t- src/excluded\n\tscanDirectories:\n\t\t- scanned\n",
		);
		file_put_contents(
			$this->directory . '/src/page.php',
			"<?php\ninclude __DIR__ . '/part.php';\ninclude __DIR__ . '/excluded/skipped.php';\n"
			. "include __DIR__ . '/../scanned/scanned.php';\ninclude __DIR__ . '/../vendor/lib/lib.php';\n"
			. "include __DIR__ . '/legacy.inc';\ninclude __DIR__ . '/banner.html';\n"
			. "include __DIR__ . '/../vendor/autoload.php';\n",
		);
		file_put_contents($this->directory . '/src/part.php', "<?php\necho 'part';\n");
		file_put_contents($this->directory . '/src/excluded/skipped.php', "<?php\n\$skipped = 1;\n");
		file_put_contents($this->directory . '/scanned/scanned.php', "<?php\n\$scanned = 1;\n");
		file_put_contents($this->directory . '/vendor/lib/lib.php', "<?php\n\$lib = 1;\n");
		file_put_contents($this->directory . '/vendor/autoload.php', "<?php\nreturn null;\n");
		file_put_contents($this->directory . '/src/legacy.inc', "<?php\n\$legacy = 1;\n");
		file_put_contents($this->directory . '/src/banner.html', "<p>Banner</p>\n");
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
	public function testFilesTheAnalyseFileFinderDoesNotGiveAreOutsideAndCodeAddedToAStaticFileIsSeen(
		array $options
	): void
	{
		foreach (['scanned/scanned.php', 'vendor/lib/lib.php', 'src/legacy.inc'] as $file) {
			file_put_contents(
				$this->directory . '/' . $file,
				"<?php\n/** @orisai-spaghetti-var-out int \$out */\n\$out = 1;\n",
			);
		}

		$outside = [
			'page.php:3 Included file src/excluded/skipped.php' . self::ExcludedMessage,
			'page.php:4 Included file scanned/scanned.php' . self::Message,
			'page.php:5 Included file vendor/lib/lib.php' . self::Message,
			'page.php:6 Included file src/legacy.inc' . self::Message,
		];
		self::assertSame($outside, $this->messages($options), 'cold');
		self::assertSame($outside, $this->messages($options), 'warm');

		file_put_contents($this->directory . '/src/banner.html', "<p>Banner</p>\n<?php if ( ?>\n");
		$withBanner = [
			...$outside,
			'page.php:7 Included file src/banner.html is outside the analysed paths and cannot be parsed: what it does is not'
				. ' followed.',
		];
		self::assertSame($withBanner, $this->messages($options), 'the static file got code');

		file_put_contents($this->directory . '/src/banner.html', "<p>Banner</p>\n");
		self::assertSame($outside, $this->messages($options), 'static again');
	}

	/**
	 * @param list<string> $options
	 *
	 * @dataProvider provideRuns
	 */
	public function testWhatExcludePathsLeavesOutOfThePathsIsExcluded(array $options): void
	{
		file_put_contents(
			$this->directory . '/src/page.php',
			"<?php\n\$count = 1;\ninclude __DIR__ . '/excluded/skipped.php';\ninclude __DIR__ . '/../vendor/lib/lib.php';\n"
			. "include __DIR__ . '/excluded/broken.php';\ninclude __DIR__ . '/excluded/static.html';\n"
			. "echo \$count === 1 ? 'same' : 'changed';\n",
		);
		file_put_contents($this->directory . '/src/excluded/skipped.php', "<?php\n\$count = 'text';\n");
		file_put_contents($this->directory . '/src/excluded/broken.php', "<?php\nif (\n");
		file_put_contents($this->directory . '/src/excluded/static.html', "<p>Static</p>\n");
		$configuration = (string) file_get_contents($this->directory . '/phpstan.neon');
		$identifiers = [...self::NotAnalysed, 'identical.alwaysTrue'];
		$notFollowed = 'page.php:7 Strict comparison using === between 1 and 1 will always evaluate to true.';
		$excluded = [
			'page.php:3 Included file src/excluded/skipped.php' . self::ExcludedMessage,
			'page.php:5 Included file src/excluded/broken.php' . self::ExcludedMessage,
			$notFollowed,
		];

		foreach ([
			'a list' => "\t\t- src/excluded\n",
			'analyse' => "\t\tanalyse:\n\t\t\t- src/excluded\n",
			'analyseAndScan' => "\t\tanalyseAndScan:\n\t\t\t- src/excluded\n",
			'a pattern' => "\t\t- '*/excluded/*'\n\t\t- 'vendor'\n",
		] as $exclude => $lines) {
			file_put_contents(
				$this->directory . '/phpstan.neon',
				str_replace("\t\t- src/excluded\n", $lines, $configuration),
			);
			self::assertSame($excluded, $this->messages($options, null, null, $identifiers), $exclude . ', cold');
			self::assertSame($excluded, $this->messages($options, null, null, $identifiers), $exclude . ', warm');
		}

		file_put_contents(
			$this->directory . '/phpstan.neon',
			str_replace("\t\t- src/excluded\n", "\t\t- src/excluded/broken.php\n", $configuration),
		);
		self::assertSame([
			'page.php:5 Included file src/excluded/broken.php' . self::ExcludedMessage,
		], $this->messages($options, null, null, $identifiers), 'no longer excluded');

		file_put_contents($this->directory . '/phpstan.neon', $configuration);
		self::assertSame($excluded, $this->messages($options, null, null, $identifiers), 'excluded again');
	}

	/**
	 * @param list<string> $options
	 *
	 * @dataProvider provideRuns
	 */
	public function testTheHeaderOfAnExcludedFileIsNotThere(array $options): void
	{
		$this->writeIncludersOfExcluded();
		$configuration = (string) file_get_contents($this->directory . '/phpstan.neon');
		$message = 'Included file src/excluded/skipped.php' . self::ExcludedMessage;
		$notFollowed = [
			'page.php:11 ' . $message,
			"page.php:12 Dumped type: array{'text', mixed}",
			'page.php:4 ' . $message,
			'page.php:5 ' . $message,
			"page.php:6 Dumped type: array{'text', mixed}",
			'part.php:2 Variable $count declared by the file header is never read by the file or the files it includes.',
			'part.php:3 ' . $message,
		];

		$this->writeExcluded('');
		self::assertSame($notFollowed, $this->messages($options, null, null, null), 'without a header');
		foreach (['int', 'int|UnknownClass', 'array{'] as $type) {
			$this->writeExcluded(self::header($type));
			self::assertSame(
				$notFollowed,
				$this->messages(['-vvv', ...$options], null, null, null),
				'declaring ' . $type,
			);
			if ($options === []) {
				self::assertStringContainsString(
					' 0 files will be reanalysed.',
					$this->errorOutput,
					'declaring ' . $type,
				);
			}

			self::assertSame($notFollowed, $this->firstRun($options), 'declaring ' . $type . ', first run');
		}

		$this->writeExcluded(self::header('int'));
		file_put_contents(
			$this->directory . '/phpstan.neon',
			str_replace('src/excluded', 'src/other (?)', $configuration),
		);
		$followed = $this->messages($options, null, null, null);
		self::assertContains(
			'page.php:4 Variable $count of included file src/excluded/skipped.php expects int, string given.',
			$followed,
			'no longer excluded',
		);
		self::assertContains(
			'skipped.php:2 PHPDoc tag @var for variable $needed contains unknown class UnknownClass.',
			$followed,
			'no longer excluded',
		);
		self::assertSame($followed, $this->firstRun($options), 'no longer excluded, first run');

		file_put_contents($this->directory . '/phpstan.neon', $configuration);
		self::assertSame($notFollowed, $this->messages($options, null, null, null), 'excluded again');

		file_put_contents($this->directory . '/src/excluded/skipped.php', "<p>Static</p>\n");
		$static = array_values(array_filter(
			$notFollowed,
			static fn (string $found): bool => strpos($found, $message) === false,
		));
		self::assertSame($static, $this->messages($options, null, null, null), 'without code');

		$this->writeExcluded(self::header('int'));
		self::assertSame($notFollowed, $this->messages($options, null, null, null), 'with code again');
	}

	public function testAnEditOfTheHeaderOfAnExcludedFileWalksNoIncluderAgain(): void
	{
		$this->writeIncludersOfExcluded();
		$this->writeExcluded(self::header('int'));
		file_put_contents(
			$this->directory . '/exclude.neon',
			"parameters:\n\texcludePaths:\n\t\t- " . $this->directory . "/src/excluded\n",
		);

		self::assertGreaterThan(0, $this->walks());
		foreach ([self::header('string'), self::header('int|string'), ''] as $header) {
			$this->writeExcluded($header);
			self::assertSame(0, $this->walks(), $header);
		}

		// The includer by a path only its scope knows.
		unlink($this->directory . '/src/excluded/skipped.php');
		self::assertGreaterThan(0, $this->walks(), 'deleted');
	}

	private function writeIncludersOfExcluded(): void
	{
		file_put_contents(
			$this->directory . '/src/page.php',
			"<?php\n\$count = 'text';\n\$name = 'skipped';\ninclude __DIR__ . '/excluded/skipped.php';\n"
			. "include __DIR__ . '/excluded/' . \$name . '.php';\n\\PHPStan\\dumpType([\$count, \$given ?? null]);\n"
			. "include __DIR__ . '/part.php';\nfunction including(): void\n{\n\t\$count = 'text';\n"
			. "\tinclude __DIR__ . '/excluded/skipped.php';\n\t\\PHPStan\\dumpType([\$count, \$given ?? null]);\n}\n",
		);
		file_put_contents(
			$this->directory . '/src/part.php',
			"<?php\n/** @var string \$count */\ninclude __DIR__ . '/excluded/skipped.php';\n",
		);
	}

	private function writeExcluded(string $header): void
	{
		file_put_contents($this->directory . '/src/excluded/skipped.php', "<?php\n" . $header . "\necho 'skipped';\n");
	}

	private static function header(string $type): string
	{
		return "/**\n * @var " . $type . " \$count\n * @var UnknownClass \$needed\n"
			. " * @orisai-spaghetti-var-optional int \$unknown\n * @orisai-spaghetti-var-out list<int> \$count\n"
			. " * @orisai-spaghetti-var-out int \$given\n */";
	}

	/**
	 * @param list<string> $options
	 * @return list<string>
	 */
	private function firstRun(array $options): array
	{
		$configuration = (string) file_get_contents($this->directory . '/phpstan.neon');
		FileSystem::delete($this->directory . '/first');
		file_put_contents(
			$this->directory . '/phpstan.neon',
			str_replace('tmpDir: tmp', 'tmpDir: first', $configuration),
		);
		$messages = $this->messages($options, null, null, null);
		file_put_contents($this->directory . '/phpstan.neon', $configuration);

		return $messages;
	}

	/**
	 * How many walks a build of the summaries took.
	 */
	private function walks(): int
	{
		$process = proc_open(
			[
				PHP_BINARY,
				__DIR__ . '/build-summaries.php',
				$this->directory . '/build',
				'1',
				'--include=' . $this->directory . '/exclude.neon',
				$this->directory . '/src',
			],
			[1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
			$pipes,
		);
		self::assertTrue(is_resource($process));
		$output = (string) stream_get_contents($pipes[1]);
		$errorOutput = (string) stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);
		self::assertSame(0, proc_close($process), $output . $errorOutput);
		/** @var array{statistics: array{walks: int}} $result */
		$result = json_decode($output, true);

		return $result['statistics']['walks'];
	}

	/**
	 * @return iterable<string, array{string, list<string>}>
	 */
	public static function provideFollowed(): iterable
	{
		$file = 'vendor/lib/lib.php';
		$include = "include __DIR__ . '/../vendor/lib/lib.php';\n";

		yield 'what it assigns and unsets' => [
			"<?php\n\$a = 1;\n\$b = 1;\n" . $include . "\\PHPStan\\dumpType([\$a, \$b ?? null, \$c]);\n",
			[
				"page.php:5 Dumped type: array{'lib', mixed, 2}",
				'page.php:4 Variable $c read after the include is defined only by included file ' . $file . '.',
			],
		];

		yield 'what it returns' => [
			"<?php\n\$a = \$b = \$c = 1;\n\\PHPStan\\dumpType(include __DIR__ . '/../vendor/lib/returns.php');\n",
			["page.php:3 Dumped type: 'returned'"],
		];

		yield 'what it reads' => [
			"<?php\ninclude __DIR__ . '/../vendor/lib/reads.php';\n",
			['page.php:2 Included file vendor/lib/reads.php reads $needed, which is not defined here.'],
		];

		yield 'how it ends' => [
			"<?php\ninclude __DIR__ . '/../vendor/lib/ends.php';\necho 1;\n",
			['page.php:3 Unreachable statement - code above always terminates.'],
		];

		yield 'what it includes' => [
			"<?php\n\$a = 1;\ninclude __DIR__ . '/../vendor/lib/further.php';\n\\PHPStan\\dumpType(\$a);\n",
			["page.php:4 Dumped type: 'lib'"],
		];

		yield 'a file scanned' => [
			"<?php\n\$scanned = 'text';\ninclude __DIR__ . '/../scanned/scanned.php';\n\\PHPStan\\dumpType(\$scanned);\n",
			['page.php:4 Dumped type: 1'],
		];

		yield 'a file of another extension' => [
			"<?php\n\$legacy = 'text';\ninclude __DIR__ . '/legacy.inc';\n\\PHPStan\\dumpType(\$legacy);\n",
			['page.php:4 Dumped type: 1'],
		];

		yield 'by a path only the scope knows' => [
			"<?php\n\$a = 1;\n\$name = 'lib';\ninclude __DIR__ . '/../vendor/lib/' . \$name . '.php';\n\\PHPStan\\dumpType(\$a);\n",
			["page.php:5 Dumped type: 'lib'"],
		];

		yield 'an analysed file it includes' => [
			"<?php\n\$given = 1;\ninclude __DIR__ . '/../vendor/lib/template.php';\n",
			['part.php:2 Dumped type: 1'],
		];

		yield 'an analysed file it includes, not passed what it reads' => [
			"<?php\ninclude __DIR__ . '/../vendor/lib/undeclared.php';\n",
			['page.php:2 Included file vendor/lib/undeclared.php reads $count, which is not defined here.'],
		];

		yield 'an analysed file it includes, its header not checked at an include not reported' => [
			"<?php\n\$count = 'text';\ninclude __DIR__ . '/../vendor/lib/declared.php';\n",
			[],
		];

		foreach (['excluded' => 'is excluded from the analysis', 'large' => 'is too large'] as $name => $why) {
			yield 'what it includes is ' . $name => [
				"<?php\ninclude __DIR__ . '/../vendor/lib/of_" . $name . ".php';\n",
				[
					'page.php:2 Included file vendor/lib/of_' . $name . '.php is outside the analysed paths: '
						. ($name === 'excluded' ? 'src/excluded/skipped.php' : 'vendor/lib/large.php')
						. ', which it includes, ' . $why . ', what it does is not followed.',
				],
			];
		}

		yield 'with a header' => [
			"<?php\n\$a = 1;\ninclude __DIR__ . '/../vendor/lib/header.php';\n\\PHPStan\\dumpType([\$a, \$out]);\n",
			[
				'page.php:3 Included file vendor/lib/header.php' . self::Message,
				'page.php:3 Variable $a of included file vendor/lib/header.php expects string, int given.',
				'page.php:4 Dumped type: array{1, int}',
			],
		];

		$undeclared = static fn (string $name, string $how, string $by): string => 'page.php:3 Variable $' . $name
			. ' read after the include ' . $how . ' by included file ' . $by . ', which does not declare it as an output.';
		$overwritten = 'vendor/lib/overwrites.php';
		$read = '\\PHPStan\\dumpType([$count, $always, $kept, $maybe]);' . "\n"
			. '\\PHPStan\\dumpType([$gone ?? null, $mayGo ?? null]);' . "\n";
		$dumped = [
			'page.php:4 Dumped type: array{1, mixed, 1, mixed}',
			'page.php:5 Dumped type: array{mixed, mixed}',
			$undeclared('always', 'is overwritten', '%s'),
			$undeclared('maybe', 'may be overwritten', '%s'),
			$undeclared('gone', 'is unset', '%s'),
		];
		$had = "<?php\n\$count = \$always = \$kept = \$maybe = \$gone = \$mayGo = \$both = 1;\n";

		yield 'with a header not naming what it writes' => [
			$had . "include __DIR__ . '/../" . $overwritten . "';\n" . $read,
			[
				'page.php:3 Included file ' . $overwritten . self::Message,
				...str_replace('%s', $overwritten, $dumped),
				$undeclared('mayGo', 'may be unset', $overwritten),
			],
		];

		yield 'with a header not naming what it writes, included by an analysed file with a header' => [
			$had . "include __DIR__ . '/passing.php';\n" . $read,
			[
				...str_replace('%s', 'src/passing.php', $dumped),
				$undeclared('mayGo', 'may be overwritten', 'src/passing.php'),
			],
		];

		yield 'with a header not naming what it writes, which the includer does not have' => [
			"<?php\n\$count = 1;\ninclude __DIR__ . '/../" . $overwritten . "';\necho \$always;\n",
			[
				'page.php:3 Included file ' . $overwritten . self::Message,
				'page.php:3 Variable $always read after the include is defined only by included file ' . $overwritten . '.',
				'page.php:4 Parameter #1 (mixed) of echo cannot be converted to string.',
			],
		];

		yield 'with a header not naming what it both writes and unsets' => [
			$had . "include __DIR__ . '/../" . $overwritten . "';\n\\PHPStan\\dumpType(\$both ?? null);\n",
			[
				'page.php:3 Included file ' . $overwritten . self::Message,
				'page.php:4 Dumped type: mixed',
				$undeclared('both', 'may be overwritten', $overwritten),
			],
		];

		yield 'with a header not naming what it writes, in one of the targets' => [
			"<?php\n\$count = \$always = \$both = 1;\ninclude __DIR__ . (rand(0, 1) === 1 ? '/../" . $overwritten
			. "' : '/empty.php');\n\\PHPStan\\dumpType([\$always, \$both ?? null]);\n",
			[
				'page.php:3 Included file ' . $overwritten . self::Message,
				'page.php:4 Dumped type: array{mixed, mixed}',
				$undeclared('always', 'is overwritten', $overwritten),
				$undeclared('both', 'may be overwritten', $overwritten),
			],
		];
	}

	/**
	 * @param list<string> $expected
	 *
	 * @dataProvider provideFollowed
	 */
	public function testAFileOutsideWithoutAHeaderIsFollowed(string $page, array $expected): void
	{
		$library = [
			'lib' => "\$a = 'lib';\nunset(\$b);\n\$c = 2;\n",
			'returns' => "return 'returned';\n",
			'reads' => "echo \$needed;\n",
			'ends' => "exit;\n",
			'further' => "require __DIR__ . '/lib.php';\n",
			'template' => "include __DIR__ . '/../../src/part.php';\n",
			'of_excluded' => "include __DIR__ . '/../../src/excluded/skipped.php';\n",
			'of_large' => "include __DIR__ . '/large.php';\n",
			'large' => str_repeat("echo 'some text';\n", 40_000),
			'undeclared' => "include __DIR__ . '/../../src/undeclared.php';\n",
			'declared' => "include __DIR__ . '/../../src/declared.php';\n",
			'overwrites' => "/** @var int \$count */\necho \$count;\n\$always = 'text';\n"
				. "if (rand(0, 1) === 1) {\n\t\$maybe = 'text';\n\tunset(\$mayGo);\n\t\$both = 'text';\n\tunset(\$both);\n}\n"
				. "unset(\$gone);\n",
			'header' => "/**\n * @var string \$a\n * @orisai-spaghetti-var-out int \$out\n */\necho \$a;\n\$a = 5;\n",
		];
		foreach ($library as $name => $code) {
			file_put_contents($this->directory . '/vendor/lib/' . $name . '.php', "<?php\n" . $code);
		}

		file_put_contents($this->directory . '/src/part.php', "<?php\n\\PHPStan\\dumpType(\$given ?? null);\n");
		file_put_contents($this->directory . '/src/undeclared.php', "<?php\necho \$count;\n");
		file_put_contents($this->directory . '/src/declared.php', "<?php\n/** @var int \$count */\necho \$count;\n");
		file_put_contents($this->directory . '/src/empty.php', "<?php\n");
		file_put_contents(
			$this->directory . '/src/passing.php',
			"<?php\n/** @var int \$count */\ninclude __DIR__ . '/../vendor/lib/overwrites.php';\n",
		);
		file_put_contents($this->directory . '/src/page.php', $page);
		sort($expected);
		$messages = array_values(array_filter(
			$this->messages([], null, null, null),
			static fn (string $message): bool => strpos($message, 'page.php:') === 0
				|| in_array($message, $expected, true),
		));
		self::assertSame($expected, $messages, 'first run');
		self::assertSame($messages, array_values(array_filter(
			$this->messages(['-vvv'], null, null, null),
			static fn (string $message): bool => strpos($message, 'page.php:') === 0
				|| in_array($message, $expected, true),
		)), 'warm');
		self::assertStringContainsString(' 0 files will be reanalysed.', $this->errorOutput);
	}

	/**
	 * @param list<string> $options
	 *
	 * @dataProvider provideRuns
	 */
	public function testAnEditOfAFollowedFileOrOfOneItIncludesIsSeenByTheIncluder(array $options): void
	{
		$page = "<?php\n\$a = 1;\ninclude __DIR__ . '/../vendor/lib/lib.php';\n\\PHPStan\\dumpType(\$a);\n";
		file_put_contents($this->directory . '/src/page.php', $page);
		$dumped = static fn (string $type): string => 'page.php:4 Dumped type: ' . $type;
		$not = static fn (string $what): string => 'page.php:3 Included file vendor/lib/lib.php is outside the analysed paths'
			. $what . ' is not followed.';
		$further = "include __DIR__ . '/further.php';";
		foreach ([
			'an assignment' => ["\$a = 'text';", '', [$dumped("'text'")]],
			'another' => ['$a = 2.0;', '', [$dumped('2.0')]],
			'a further include' => [$further, '$a = 3;', [$dumped('3')]],
			'an edit of the further file' => [$further, '$a = 4;', [$dumped('4')]],
			'a parse error there' => [$further, 'if (', [
				$dumped('1'),
				$not(': vendor/lib/further.php, which it includes, cannot be parsed, what it does'),
			]],
			'an include not known' => ['include $_GET["a"];', '', [
				$dumped('1'),
				$not(': an include in vendor/lib/lib.php cannot be resolved to a file, what it does'),
			]],
			'a parse error' => ['if (', '', [$dumped('1'), $not(' and cannot be parsed: what it does')]],
			'a header' => ["/** @orisai-spaghetti-var-out float \$a */\n\$a = 'x';", '', [
				$dumped('float'),
				$not(': what it does'),
			]],
			'a header not naming what the code writes' => ["/** @orisai-spaghetti-var-optional int \$b */\n\$a = 'x';", '', [
				$dumped('mixed'),
				$not(': what it does'),
				'page.php:3 Variable $a read after the include is overwritten by included file vendor/lib/lib.php, which does'
					. ' not declare it as an output.',
			]],
			'the code no longer writing it' => ['/** @orisai-spaghetti-var-optional int $b */', '', [
				$dumped('1'),
				$not(': what it does'),
			]],
			'nothing' => ['', '', [$dumped('1')]],
		] as $what => [$code, $furtherCode, $expected]) {
			file_put_contents($this->directory . '/vendor/lib/lib.php', "<?php\n" . $code . "\n");
			file_put_contents($this->directory . '/vendor/lib/further.php', "<?php\n" . $furtherCode . "\n");
			sort($expected);
			self::assertSame($expected, $this->messages($options, null, null, null), $what);
			self::assertSame($expected, $this->firstRun($options), $what . ', first run');
		}
	}

	public function testAFileTooLargeToFollowIsReported(): void
	{
		file_put_contents($this->directory . '/src/page.php', "<?php\ninclude __DIR__ . '/../vendor/lib/lib.php';\n");
		file_put_contents(
			$this->directory . '/vendor/lib/lib.php',
			"<?php\n" . str_repeat("echo 'some text';\n", 40_000),
		);

		self::assertSame([
			'page.php:2 Included file vendor/lib/lib.php is outside the analysed paths and too large: what it does is not'
				. ' followed.',
		], $this->messages([]));
	}

	public function testAFileExcludedFromPathsOfTheCommandLineIsExcluded(): void
	{
		$configuration = (string) file_get_contents($this->directory . '/phpstan.neon');
		file_put_contents(
			$this->directory . '/phpstan.neon',
			str_replace("\tpaths:\n\t\t- src\n", '', $configuration),
		);

		self::assertContains(
			'page.php:3 Included file src/excluded/skipped.php' . self::ExcludedMessage,
			$this->messages(['src']),
		);
	}

	public function testAnIncludeByTheRealPathOfCodeConfiguredThroughASymlinkIsOfAnAnalysedFile(): void
	{
		$configuration = (string) file_get_contents($this->directory . '/phpstan.neon');
		file_put_contents(
			$this->directory . '/phpstan.neon',
			str_replace(["\t\t- src\n", 'src/excluded'], ["\t\t- link\n", 'link/excluded'], $configuration),
		);
		file_put_contents(
			$this->directory . '/src/page.php',
			"<?php\ninclude '" . $this->directory . "/src/part.php';\ninclude '" . $this->directory
			. "/src/excluded/skipped.php';\ninclude '" . $this->directory . "/vendor/lib/lib.php';\n",
		);
		file_put_contents($this->directory . '/vendor/lib/lib.php', "<?php\nif (\n");
		symlink($this->directory . '/src', $this->directory . '/link');
		try {
			self::assertSame([
				'page.php:3 Included file link/excluded/skipped.php' . self::ExcludedMessage,
				'page.php:4 Included file vendor/lib/lib.php is outside the analysed paths and cannot be parsed: what it does is'
					. ' not followed.',
			], $this->messages([]));
		} finally {
			unlink($this->directory . '/link');
		}
	}

	/**
	 * @return iterable<string, array{string}>
	 */
	public static function provideOutsideFiles(): iterable
	{
		yield 'excluded' => ['src/excluded/skipped.php'];
		yield 'scanned' => ['scanned/scanned.php'];
		yield 'of a package' => ['vendor/lib/lib.php'];
		yield 'of another extension' => ['src/legacy.inc'];
	}

	/**
	 * @dataProvider provideOutsideFiles
	 */
	public function testAnEditOfAnOutsideFileChangesTheFindingOfTheHeader(string $file): void
	{
		$this->writeHeaderIncluding($file);
		self::assertSame([self::Unused], $this->messages([], null, null, self::Header), 'reads another variable');
		self::assertSame([self::Unused], $this->messages([], null, null, self::Header), 'warm');

		file_put_contents($this->directory . '/' . $file, "<?php\necho \$count;\n");
		self::assertSame([], $this->messages([], null, null, self::Header), 'reads it');
	}

	public function testTheTagsOfAnAnalysedFileOnlyAreReported(): void
	{
		$tags = "<?php\n/** @orisai-spaghetti-var-optinal int \$count */\n\$part = 1;\n"
			. "/** @orisai-spaghetti-var-out int \$part */\n\$part = 2;\n";
		foreach (['src/part.php', 'src/excluded/skipped.php', 'scanned/scanned.php', 'vendor/lib/lib.php'] as $file) {
			file_put_contents($this->directory . '/' . $file, $tags);
		}

		self::assertSame([
			'part.php:2 Unknown PHPDoc tag @orisai-spaghetti-var-optinal.',
			'part.php:4 PHPDoc tag @orisai-spaghetti-var-out is only read in the file\'s header doc block; here it is ignored.',
		], $this->messages([], null, null, ['orisai.spaghetti.unknownTag', 'orisai.spaghetti.outputTagNotInHeader']));
	}

	public function testNoTipAdvisesAHeaderOfAnExcludedFile(): void
	{
		$this->writeHeaderIncluding('src/excluded/skipped.php');
		$this->writeExcluded('include $_GET[\'file\'];');

		self::assertCount(2, $this->messages([], null, null, [...self::Header, ...self::NotAnalysed]));
		self::assertSame([
			'Whether the variable is used is not judged. Remove the file from excludePaths, or remove the tag if nothing'
				. ' there reads the variable.',
			'The variables it defines are not known here and those it reads are not checked; its header is ignored. Remove'
				. ' the file from excludePaths to have it analysed.',
		], $this->tips);
	}

	/**
	 * @return iterable<string, array{string, string|null}> the file, and how it may read the variable, '' where it does
	 *     and null where it cannot
	 */
	public static function provideExcludedCode(): iterable
	{
		$unread = 'cannot be parsed or is too large, so it may read it';
		$includes = 'includes a further file, which may read it';

		yield 'nothing' => ["<?php\necho 1;\n", null];
		yield 'a header declaring it' => ["<?php\n/** @var int \$count */ echo 1;\n", null];
		yield 'a header declaring another' => ["<?php\n/** @var int \$other */ include \$_GET['file'];\n", $includes];
		yield 'a use' => ["<?php\n/** @var int \$other */ echo \$count;\n", ''];
		yield 'a use by its name' => ["<?php\nextract(compact('count'));\n", ''];
		yield 'a use by a name' => [
			"<?php\necho count(get_defined_vars());\n",
			'where get_defined_vars() may use it by name',
		];

		yield 'a parse error' => ["<?php\nif (\n", $unread];
		yield 'a syntax no PHP has' => ["<?php\nclass { function } \$\$\$ => ;\n", $unread];
		yield 'nested too deep to parse' => ["<?php\n\$a = " . str_repeat('[', 200_000) . ";\n", $unread];
		yield 'large' => ["<?php\n" . str_repeat("echo 'some text';\n", 300_000), $unread];
		yield 'garbage' => [str_repeat("\x00\xff\x1b\x80", 1_000), null];
		yield 'garbage with a tag' => [str_repeat("\x00\xff\x1b\x80", 1_000) . "<?php \x00\xff\x01'", $unread];
		yield 'empty' => ['', null];
	}

	/**
	 * @dataProvider provideExcludedCode
	 */
	public function testAnExcludedFileWhateverItHoldsMayReadWhatItDoesNotTell(string $code, ?string $how): void
	{
		$this->writeHeaderIncluding('src/excluded/skipped.php');
		file_put_contents($this->directory . '/src/excluded/skipped.php', $code);

		self::assertSame(self::judged($how), $this->messages([], null, null, self::Header));
	}

	public function testAnExcludedFileThatCannotBeReadMayReadTheVariable(): void
	{
		$file = $this->directory . '/src/excluded/skipped.php';
		$this->writeHeaderIncluding('src/excluded/skipped.php');
		chmod($file, 0);
		try {
			if (is_readable($file)) {
				self::markTestSkipped('The user running the tests reads every file.');
			}

			self::assertSame([
				...self::judged('cannot be parsed or is too large, so it may read it'),
				'part.php:3 Included file src/excluded/skipped.php' . self::ExcludedMessage,
			], $this->messages([], null, null, [...self::Header, ...self::NotAnalysed]));
		} finally {
			chmod($file, 0600);
		}
	}

	/**
	 * @return list<string>
	 */
	private static function judged(?string $how): array
	{
		if ($how === null) {
			return [self::Unused];
		}

		return $how === ''
			? []
			: [
				'part.php:2 Variable $count declared by the file header is not read by the known code, but src/part.php'
				. ' includes src/excluded/skipped.php, which is excluded from the analysis and ' . $how . '.',
			];
	}

	/**
	 * @return iterable<string, array{string}>
	 */
	public static function provideFilesReadingNothing(): iterable
	{
		yield 'without code' => ['src/banner.html'];
		yield 'Composer\'s autoloader' => ['vendor/autoload.php'];
		yield 'missing' => ['src/missing.php'];
	}

	/**
	 * @dataProvider provideFilesReadingNothing
	 */
	public function testAFileThatRunsNoCodeOfItsOwnReadsNoHeaderVariable(string $file): void
	{
		$this->writeHeaderIncluding($file);

		self::assertSame([self::Unused], $this->messages([], null, null, self::Header));
	}

	/**
	 * @param list<string> $options
	 *
	 * @dataProvider provideRuns
	 */
	public function testEachAnswerOfAnOutsideFileFollowsItsContent(array $options): void
	{
		$file = 'vendor/lib/lib.php';
		$this->writeHeaderIncluding($file);
		$contents = [
			'nothing read' => ['echo 1;', [self::Unused]],
			'a read' => ['echo $count;', []],
			'a read by name' => ['echo count(get_defined_vars());', [self::mayReadIn(
				'get_defined_vars() in ' . $file . ' may use it by name',
			)]],
			'an include' => ['include $_GET[\'file\'];', [self::mayReadIn(
				'an include in ' . $file . ' cannot be resolved to a file, which may read it',
			)]],
			'an include in a function' => ['function load() { include $_GET[\'file\']; }', [self::mayRead(
				$file,
				'includes a further file, which may read it through global',
			)]],
			'a parse error' => ['echo', [self::mayRead($file, 'cannot be parsed, so it may read it')]],
			'a header declaring it' => ['/** @var int $count */ echo 1;', []],
			'a header declaring another' => ['/** @var int $other */ include $_GET[\'file\'];', [self::Unused]],
			'a licence' => ['/** Licence. */ include $_GET[\'file\'];', [self::mayReadIn(
				'an include in ' . $file . ' cannot be resolved to a file, which may read it',
			)]],
		];
		foreach ($contents as $what => [$code, $expected]) {
			file_put_contents($this->directory . '/' . $file, "<?php\n" . $code . "\n");
			self::assertSame($expected, $this->messages($options, null, null, self::Header), $what);
		}
	}

	/**
	 * @param list<string> $options
	 *
	 * @dataProvider provideRuns
	 */
	public function testAFileThatGetsCodeOrIsAnalysedChangesTheFindingOfTheHeader(array $options): void
	{
		$this->writeHeaderIncluding('src/banner.html');
		self::assertSame([self::Unused], $this->messages($options, null, null, self::Header), 'static');

		file_put_contents($this->directory . '/src/banner.html', "<?php echo \$count; ?>\n");
		self::assertSame([], $this->messages($options, null, null, self::Header), 'with code');

		file_put_contents($this->directory . '/scanned/scanned.php', "<?php\ninclude __DIR__ . '/other.html';\n");
		file_put_contents($this->directory . '/scanned/other.html', "<p>Text</p>\n");
		$this->writeHeaderIncluding('scanned/scanned.php');
		self::assertSame([self::Unused], $this->messages($options, null, null, self::Header), 'a file not analysed');

		file_put_contents($this->directory . '/scanned/other.html', "<?php echo \$count; ?>\n");
		self::assertSame([], $this->messages($options, null, null, self::Header), 'a file it includes with code');

		file_put_contents($this->directory . '/scanned/other.html', "<p>Text</p>\n");

		$configuration = (string) file_get_contents($this->directory . '/phpstan.neon');
		file_put_contents(
			$this->directory . '/phpstan.neon',
			str_replace("\t\t- src\n\texclude", "\t\t- src\n\t\t- scanned\n\texclude", $configuration),
		);
		self::assertSame([self::Unused], $this->messages($options, null, null, self::Header), 'the file analysed');
	}

	private function writeHeaderIncluding(string $file): void
	{
		file_put_contents($this->directory . '/src/page.php', "<?php\n\$count = 1;\ninclude __DIR__ . '/part.php';\n");
		file_put_contents(
			$this->directory . '/src/part.php',
			"<?php\n/** @var int \$count */\ninclude __DIR__ . '/../" . $file . "';\n",
		);
	}

	private static function mayReadIn(string $where): string
	{
		return 'part.php:2 Variable $count declared by the file header is not read by the known code, but ' . $where . '.';
	}

	private static function mayRead(string $file, string $how): string
	{
		return 'part.php:2 Variable $count declared by the file header is not read by the known code, but'
			. ' src/part.php includes ' . $file . ', which is outside the analysed paths and ' . $how . '.';
	}

	public function testComposersAutoloaderInTheConfiguredVendorDirectoryIsNotReported(): void
	{
		$project = $this->directory . '/custom';
		foreach (['src', 'libs/deps/other', 'vendor', 'tools', 'deps2'] as $directory) {
			@mkdir($project . '/' . $directory, 0777, true);
		}

		file_put_contents(
			$project . '/phpstan.neon',
			"includes:\n\t- " . self::Root . "/extension.neon\n\nparameters:\n\tlevel: max\n\ttmpDir: tmp\n\tpaths:\n\t\t- src\n",
		);
		file_put_contents($project . '/composer.json', '{"config": {"vendor-dir": "libs/deps"}}');
		file_put_contents(
			$project . '/src/page.php',
			"<?php\ninclude __DIR__ . '/../libs/deps/autoload.php';\ninclude __DIR__ . '/../vendor/autoload.php';\n"
			. "include __DIR__ . '/../libs/deps/other/lib.php';\ninclude __DIR__ . '/../tools/autoload.php';\n"
			. "include __DIR__ . '/../deps2/autoload.php';\n",
		);
		foreach (['libs/deps/autoload.php', 'vendor/autoload.php', 'libs/deps/other/lib.php', 'tools/autoload.php', 'deps2/autoload.php'] as $file) {
			file_put_contents(
				$project . '/' . $file,
				"<?php\n/** @orisai-spaghetti-var-out int \$out */\n\$out = 1;\n",
			);
		}

		$reported = [
			'page.php:3 Included file vendor/autoload.php' . self::Message,
			'page.php:4 Included file libs/deps/other/lib.php' . self::Message,
			'page.php:5 Included file tools/autoload.php' . self::Message,
		];
		self::assertSame(
			[...$reported, 'page.php:6 Included file deps2/autoload.php' . self::Message],
			$this->messages([], $project),
			'config.vendor-dir',
		);
		self::assertSame($reported, $this->messages([], $project, 'deps2'), 'COMPOSER_VENDOR_DIR');

		file_put_contents($project . '/composer.json', '{}');
		self::assertSame([
			'page.php:2 Included file libs/deps/autoload.php' . self::Message,
			'page.php:4 Included file libs/deps/other/lib.php' . self::Message,
			'page.php:5 Included file tools/autoload.php' . self::Message,
			'page.php:6 Included file deps2/autoload.php' . self::Message,
		], $this->messages([], $project), 'the default vendor directory after composer.json changed');
	}

	/**
	 * @param list<string> $options
	 * @param list<string>|null $identifiers null for every finding
	 * @return list<string>
	 */
	private function messages(
		array $options,
		?string $project = null,
		?string $vendorDirectory = null,
		?array $identifiers = self::NotAnalysed
	): array
	{
		// The project's Composer configuration alone decides; the profile's own COMPOSER and COMPOSER_VENDOR_DIR do not.
		$environment = getenv();
		unset($environment['COMPOSER'], $environment['COMPOSER_VENDOR_DIR']);
		if ($vendorDirectory !== null) {
			$environment['COMPOSER_VENDOR_DIR'] = $vendorDirectory;
		}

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
			$project ?? $this->directory,
			$environment,
		);
		self::assertTrue(is_resource($process));
		$output = (string) stream_get_contents($pipes[1]);
		$errorOutput = (string) stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);
		proc_close($process);
		$this->errorOutput = $errorOutput;

		$jsonStart = strpos($output, '{"totals"');
		self::assertNotFalse($jsonStart, $output . $errorOutput);
		$result = json_decode(substr($output, $jsonStart), true);
		self::assertIsArray($result);
		self::assertSame([], $result['errors'] ?? null, $output);
		$files = $result['files'] ?? null;
		self::assertTrue(is_array($files));

		$messages = [];
		$this->tips = [];
		foreach ($files as $file => $fileResult) {
			self::assertIsString($file);
			self::assertIsArray($fileResult);
			$fileMessages = $fileResult['messages'] ?? [];
			self::assertIsArray($fileMessages);
			foreach ($fileMessages as $message) {
				self::assertIsArray($message);
				if ($identifiers !== null && !in_array($message['identifier'] ?? null, $identifiers, true)) {
					continue;
				}

				$line = $message['line'] ?? 0;
				$text = $message['message'] ?? '';
				$tip = $message['tip'] ?? '';
				self::assertIsString($tip);
				$this->tips[] = $tip;
				self::assertIsInt($line);
				self::assertIsString($text);
				$messages[] = substr($file, (int) strrpos($file, '/') + 1) . ':' . $line . ' ' . $text;
			}
		}

		sort($messages);

		return $messages;
	}

}
