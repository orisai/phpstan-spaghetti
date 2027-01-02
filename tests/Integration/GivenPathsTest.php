<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Integration;

use OriPhpstan\Spaghetti\Summary\FileUniverse;
use PHPStan\DependencyInjection\ContainerFactory;
use PHPUnit\Framework\TestCase;
use Tests\OriPhpstan\Spaghetti\Extension;
use Tests\OriPhpstan\Spaghetti\Toolkit\TempDirectory;
use function array_map;
use function fclose;
use function file_put_contents;
use function getenv;
use function glob;
use function is_resource;
use function is_string;
use function mkdir;
use function proc_close;
use function proc_open;
use function sort;
use function stream_get_contents;
use const PHP_BINARY;

/**
 * A run given files on the command line shares the summaries of the configured paths where they would be the same.
 */
final class GivenPathsTest extends TestCase
{

	private const Root = __DIR__ . '/../..';

	private const Files = [
		'src/page.php' => "<?php\n\$title = value();\ninclude __DIR__ . '/parts/part.php';\n",
		'src/parts/part.php' => "<?php\n\\PHPStan\\dumpType(\$title);\n",
		'src/lib/functions.php' => "<?php\nfunction value(): string\n{\n\treturn 'a';\n}\n",
		'src/lib/Named.php' => "<?php\nfinal class Named\n{\n\tpublic function value(): string\n\t{\n\t\treturn 'a';\n\t}\n}\n",
		'src/twice/one.php' => "<?php\nconst Limit = 1;\n",
		'src/twice/two.php' => "<?php\nconst Limit = 'two';\n",
		'src/twice/first.php' => "<?php\nfunction twice(): int\n{\n\treturn 1;\n}\n",
		'src/twice/second.php' => "<?php\nfunction twice(): string\n{\n\treturn 'a';\n}\n",
		'src/twice/ClassOne.php' => "<?php\nfinal class Twice\n{\n}\n",
		'src/twice/ClassTwo.php' => "<?php\nabstract class Twice\n{\n}\n",
		'other/other.php' => "<?php\necho 1;\n",
		'scanned.php' => "<?php\nfinal class Named\n{\n}\n",
	];

	private string $directory;

	protected function setUp(): void
	{
		$this->directory = TempDirectory::inProject('given-paths');
		foreach (['/src/parts', '/src/lib', '/src/twice', '/other'] as $directory) {
			@mkdir($this->directory . $directory, 0777, true);
		}

		foreach (self::Files as $file => $contents) {
			file_put_contents($this->directory . '/' . $file, $contents);
		}

		$this->writeConfiguration("\tpaths:\n\t\t- src\n");
	}

	/**
	 * @param list<string> $given
	 * @param list<string> $expected
	 * @param list<string> $configured
	 * @param list<string> $scanned
	 *
	 * @dataProvider provideGivenPaths
	 */
	public function testOnlyPathsChangingASymbolOrAFileAreRootsOfTheirOwn(
		array $given,
		array $expected,
		array $configured = ['src'],
		array $scanned = []
	): void
	{
		$paths = $this->absolute($configured);
		$container = (new ContainerFactory($this->directory))->create(
			$this->directory . '/tmp',
			Extension::configs(),
			$this->absolute($given),
			[],
			$paths,
			'0',
			null,
			null,
			null,
			null,
			['paths' => $paths, 'scanFiles' => $this->absolute($scanned)],
		);

		self::assertSame($this->absolute($expected), $container->getByType(FileUniverse::class)->getPaths());
	}

	/**
	 * @return iterable<string, array{0: list<string>, 1: list<string>, 2?: list<string>, 3?: list<string>}>
	 */
	public static function provideGivenPaths(): iterable
	{
		yield 'the configured path' => [['src'], ['src']];
		yield 'none' => [[], ['src']];
		yield 'a file' => [['src/page.php'], ['src']];
		yield 'files and a directory' => [['src/parts', 'src/page.php'], ['src']];
		yield 'a function named as a method elsewhere' => [['src/lib/functions.php'], ['src']];
		yield 'a class' => [['src/lib/Named.php'], ['src']];
		yield 'a directory of functions' => [['src/lib'], ['src']];
		yield 'a file outside' => [['src/page.php', 'other/other.php'], ['src', 'src/page.php', 'other/other.php']];
		yield 'a function declared twice' => [['src/twice/first.php'], ['src', 'src/twice/first.php']];
		yield 'a directory of a function declared twice' => [['src/twice'], ['src', 'src/twice']];
		yield 'a constant declared elsewhere' => [['src/twice/one.php'], ['src', 'src/twice/one.php']];
		yield 'a class declared elsewhere' => [['src/twice/ClassOne.php'], ['src', 'src/twice/ClassOne.php']];
		yield 'a class a scanned file declares' => [
			['src/lib/Named.php'],
			['src', 'src/lib/Named.php'],
			['src'],
			['scanned.php'],
		];

		yield 'the first configured path' => [['src'], ['src', 'other'], ['src', 'other']];
		yield 'a later configured path' => [['other'], ['src', 'other'], ['src', 'other']];
	}

	public function testARunGivenAFileReusesTheSummariesOfTheConfiguredPaths(): void
	{
		$all = $this->analyse([]);
		$stores = $this->stores();
		self::assertCount(1, $stores);

		self::assertSame($all, $this->analyse(['src/parts/part.php']));
		self::assertSame($stores, $this->stores());

		$this->analyse(['src/parts/part.php', 'src/twice/first.php']);
		self::assertNotSame($stores, $this->stores());
	}

	public function testPathsOfTheCommandLineGiveTheFindingsOfThePathsOfTheConfiguration(): void
	{
		$configured = $this->analyse([]);

		$this->writeConfiguration('');
		self::assertSame($configured, $this->analyse(['src']));
	}

	private function writeConfiguration(string $paths): void
	{
		file_put_contents(
			$this->directory . '/phpstan.neon',
			"includes:\n\t- " . self::Root . "/extension.neon\n\nparameters:\n\tlevel: max\n\ttmpDir: tmp\n" . $paths,
		);
	}

	/**
	 * @param list<string> $paths
	 * @return list<string>
	 */
	private function absolute(array $paths): array
	{
		return array_map(fn (string $path): string => $this->directory . '/' . $path, $paths);
	}

	/**
	 * @param list<string> $paths
	 */
	private function analyse(array $paths): string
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
				'-c',
				'phpstan.neon',
				...$paths,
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
		self::assertStringContainsString('Dumped type: string', $output, $errorOutput);

		return $output;
	}

	/**
	 * @return list<string>
	 */
	private function stores(): array
	{
		$files = glob($this->directory . '/tmp/orisai-spaghetti/summaries-*.ser');
		self::assertNotFalse($files);
		sort($files);

		return $files;
	}

}
