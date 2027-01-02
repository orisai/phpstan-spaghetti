<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Integration;

use Nette\Utils\FileSystem;
use PHPUnit\Framework\TestCase;
use Tests\OriPhpstan\Spaghetti\Toolkit\TempDirectory;
use function array_map;
use function dirname;
use function explode;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function getenv;
use function is_dir;
use function is_resource;
use function is_string;
use function mkdir;
use function preg_match;
use function proc_close;
use function proc_open;
use function sort;
use function str_replace;
use function stream_get_contents;
use function strlen;
use function strpos;
use function strtr;
use function substr;
use function trim;
use const DIRECTORY_SEPARATOR;
use const PHP_BINARY;

/**
 * PHPStan run on a directory a test writes: src/ is analysed, lib/ is outside the analysed paths.
 */
abstract class AnalysedDirectoryCase extends TestCase
{

	private const Root = __DIR__ . '/../..';

	protected string $directory;

	/** The identifiers of the findings a test sees. */
	protected string $identifiers = 'orisai\.|phpstan\.dumpType';

	private string $errorOutput = '';

	protected function setUp(): void
	{
		parent::setUp();
		$this->directory = TempDirectory::inProject('analysed');
		mkdir($this->directory . '/src', 0777, true);
		mkdir($this->directory . '/lib', 0777, true);
		file_put_contents(
			$this->directory . '/phpstan.neon',
			"includes:\n\t- " . self::Root . "/extension.neon\n\nparameters:\n\tlevel: 5\n\tprojectType: closed\n\ttmpDir: tmp\n\tpaths:\n\t\t- src\n"
			. "\tparallel:\n\t\tjobSize: 1\n\t\tminimumNumberOfJobsPerProcess: 1\n\t\tmaximumNumberOfProcesses: 2\n",
		);
	}

	protected function tearDown(): void
	{
		FileSystem::delete($this->directory);
		parent::tearDown();
	}

	final protected function openProject(): void
	{
		$file = $this->directory . '/phpstan.neon';
		file_put_contents($file, str_replace("\tprojectType: closed\n", '', (string) file_get_contents($file)));
	}

	final protected function setLevel(int $level): void
	{
		$file = $this->directory . '/phpstan.neon';
		file_put_contents($file, str_replace('level: 5', 'level: ' . $level, (string) file_get_contents($file)));
	}

	/**
	 * The findings of the main process alone, of workers and of a warm run.
	 *
	 * @param list<string> $expected
	 */
	final protected function assertFindings(array $expected): void
	{
		self::assertSame($expected, $this->findings(['--debug']), 'in the main process');
		// The first run kept its result: without it the workers analyse the files.
		FileSystem::delete($this->directory . '/tmp');
		self::assertSame($expected, $this->findings([]), 'in workers');
		self::assertStringContainsString('Result cache not used', $this->errorOutput);
		self::assertSame($expected, $this->findings([]), 'warm');
		self::assertStringContainsString(' 0 files will be reanalysed.', $this->errorOutput);
	}

	/**
	 * @param list<string> $options
	 * @return list<string>
	 */
	final protected function findings(array $options): array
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

		$source = strtr($this->directory, DIRECTORY_SEPARATOR, '/') . '/src/';
		$findings = [];
		foreach (array_map(static fn (string $line): string => trim($line), explode("\n", $output)) as $line) {
			$file = (int) strpos($line, '.php:');
			$line = strtr(substr($line, 0, $file), DIRECTORY_SEPARATOR, '/') . substr($line, $file);
			if (
				strpos($line, $source) === 0
				&& preg_match('~^(.+:\d+:.+) \[identifier=(?:' . $this->identifiers . ')~', $line, $match) === 1
			) {
				$findings[] = substr($match[1], strlen($source));
			}
		}

		sort($findings);

		return $findings;
	}

	/**
	 * @param array<string, array{array<string, string>, list<string>}> $cases by directory, the files (without a page,
	 *     one including `a`) and the findings
	 */
	final protected function assertCases(array $cases): void
	{
		$expected = [];
		foreach ($cases as $directory => [$files, $findings]) {
			foreach ($files + ['page' => self::include('a')] as $file => $code) {
				$this->write('src/' . $directory . '/' . $file . '.php', $code);
			}

			foreach ($findings as $finding) {
				$expected[] = $directory . '/' . $finding;
			}
		}

		sort($expected);
		$this->assertFindings($expected);
	}

	final protected function write(string $file, string $code): void
	{
		$path = $this->directory . '/' . $file;
		if (!is_dir(dirname($path))) {
			mkdir(dirname($path), 0777, true);
		}

		file_put_contents($path, "<?php\n" . $code);
	}

	final protected static function include(string $file, string $construct = 'include'): string
	{
		return $construct . " __DIR__ . '/" . $file . ".php';\n";
	}

}
