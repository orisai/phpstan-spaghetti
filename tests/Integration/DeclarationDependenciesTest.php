<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Integration;

use PHPUnit\Framework\TestCase;
use Tests\OriPhpstan\Spaghetti\Toolkit\TempDirectory;
use function basename;
use function copy;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function glob;
use function is_resource;
use function json_decode;
use function mkdir;
use function proc_close;
use function proc_open;
use function str_replace;
use function stream_get_contents;
use const PHP_BINARY;

/**
 * After any edit of a file the scripts depend on, the walks kept from the build before give what a build without them
 * does; an edit of what no walk read walks only the edited script again.
 */
final class DeclarationDependenciesTest extends TestCase
{

	private const Fixture = __DIR__ . '/Fixtures/DeclarationDependencies';

	private const Functions = 'scripts/functions.php';

	private const Repository = 'lib/Repository.php';

	/** Each edits what the edits before it left: the file, the code, its replacement and the walks that takes, null where not counted. */
	private const Edits = [
		'a comment' => [self::Repository, "<?php\n", "<?php\n\n// a comment\n", 0],
		'a comment of an included file' => [self::Functions, "<?php\n", "<?php\n\n// a comment\n", 2],
		'a comment of a file not analysed' => ['lib/outside.php', "<?php\n", "<?php\n\n// a comment\n", 1],
		'a body of a file not analysed' => ['lib/outside.php', 'return 1;', 'return 2;', 1],
		'a PHPDoc of a file not analysed' => ['lib/outside.php', '@return int', '@return string', null],
		'a body of a class' => [self::Repository, "return ['a'];", "return ['b', 'c'];", 0],
		'a body of an included file' => [self::Functions, 'return [1];', 'return [1, 2];', 2],
		'a function becoming variadic' => [self::Functions, 'return $a;', 'return func_get_args();', null],
		'a variadic function no more' => [self::Functions, 'return func_get_args();', 'return $a;', null],
		'a function becoming a generator' => [self::Functions, 'return [1, 2];', 'yield 1;', null],
		'a body an extension read by its file' => [self::Functions, "return 'told';", "return 'other';", null],
		'a body an extension read by a value' => ['lib/valued.php', "return 'valued';", "return 'other';", null],
		'a PHPDoc of a function' => [self::Functions, 'list<int>', 'list<string>', null],
		'a PHPDoc of a method' => [self::Repository, 'list<string>', 'list<bool>', null],
		'a parameter by reference no more' => [self::Functions, '&$out', '$out', null],
		'a parameter by reference' => [self::Functions, '$out, $in', '&$out, &$in', null],
		'a signature' => [self::Repository, 'rows(): array', 'rows(): ?array', null],
		'a PHPDoc of a property' => [self::Repository, '@var int', '@var string', null],
		'a constant' => [self::Repository, 'LIMIT = 10', 'LIMIT = 20', null],
		'an added method' => [
			self::Repository,
			"\t/** @var string */",
			"\tpublic static function name(): string\n\t{\n\t\treturn 'a';\n\t}\n\n\t/** @var string */",
			null,
		],
		'a changed return type of the added method' => [self::Repository, 'name(): string', 'name(): int', null],
		'a removed method' => [
			self::Repository,
			"\tpublic static function name(): int\n\t{\n\t\treturn 'a';\n\t}\n\n",
			'',
			null,
		],
		'a body of a trait' => ['scripts/Names.php', '$named;', '$named . 1;', null],
		'a path a body of a trait includes' => ['scripts/Names.php', "'/named.php'", "'/part.php'", null],
		'the top level of an included file' => [self::Functions, "\$config = 'a';", '$config = 1;', null],
		'a removed function' => [self::Functions, "function told()\n{\n\treturn 'other';\n}\n", '', null],
		'an added function' => [
			self::Functions,
			'function total(',
			"/** @return 'told' */\nfunction told()\n{\n}\n\nfunction total(",
			null,
		],
		'a syntax error in a body of a class' => [self::Repository, "['b', 'c'];", "['b', 'c'", null],
		'the syntax error repaired' => [self::Repository, "['b', 'c'", "['b', 'c'];", null],
	];

	private string $directory;

	protected function setUp(): void
	{
		$this->directory = TempDirectory::inProject('declarations');
		foreach (['ext', 'lib', 'scripts'] as $directory) {
			mkdir($this->directory . '/' . $directory, 0777, true);
			foreach ((array) glob(self::Fixture . '/' . $directory . '/*.php') as $file) {
				copy((string) $file, $this->directory . '/' . $directory . '/' . basename((string) $file));
			}
		}
	}

	public function testAnEditGivesWhatABuildWithoutKeptWalksDoes(): void
	{
		self::assertGreaterThan(5, $this->build('warm')['statistics']['walks']);
		$index = 0;
		foreach (self::Edits as $name => [$file, $code, $edited, $walks]) {
			$this->edit($file, $code, $edited);
			$warm = $this->build('warm');
			self::assertSame($this->build('cold-' . $index++)['summaries'], $warm['summaries'], $name);
			if ($walks !== null) {
				self::assertSame($walks, $warm['statistics']['walks'], $name);
			}
		}
	}

	public function testABodyReadTakenForADeclarationReadGivesAnotherAnswer(): void
	{
		$misclassified = ['--include=' . self::Fixture . '/misclassified.neon'];
		$this->build('warm', $misclassified);
		$this->edit('lib/valued.php', "return 'valued';", "return 'other';");

		self::assertNotSame(
			$this->build('cold', $misclassified)['summaries'],
			$this->build('warm', $misclassified)['summaries'],
		);
	}

	private function edit(string $file, string $code, string $edited): void
	{
		$path = $this->directory . '/' . $file;
		$contents = (string) file_get_contents($path);
		self::assertStringContainsString($code, $contents);
		file_put_contents($path, str_replace($code, $edited, $contents));
	}

	/**
	 * @param list<string> $options
	 * @return array{summaries: string, builds: int, statistics: array{walks: int, cacheHits: int}}
	 */
	private function build(string $tmp, array $options = []): array
	{
		file_put_contents(
			$this->directory . '/project.neon',
			"parameters:\n\tscanDirectories:\n\t\t- " . $this->directory . "/lib\n",
		);
		$process = proc_open(
			[
				PHP_BINARY,
				__DIR__ . '/build-summaries.php',
				$this->directory . '/' . $tmp,
				'1',
				'--require=' . $this->directory . '/ext/BodyValueExtension.php',
				'--require=' . $this->directory . '/ext/BodyReturnTypeExtension.php',
				'--include=' . $this->directory . '/project.neon',
				'--include=' . self::Fixture . '/extension.neon',
				...$options,
				$this->directory . '/scripts',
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

		/** @var array{summaries: string, builds: int, statistics: array{walks: int, cacheHits: int}} $result */
		$result = json_decode($output, true);

		return $result;
	}

}
