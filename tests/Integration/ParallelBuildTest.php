<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Integration;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\OriPhpstan\Spaghetti\Toolkit\TempDirectory;
use function array_map;
use function fclose;
use function file_put_contents;
use function function_exists;
use function glob;
use function is_dir;
use function is_resource;
use function json_decode;
use function preg_match_all;
use function proc_close;
use function proc_open;
use function realpath;
use function rmdir;
use function shell_exec;
use function stream_get_contents;
use function unlink;
use const FILE_APPEND;
use const GLOB_BRACE;
use const GLOB_ONLYDIR;
use const PHP_BINARY;

/**
 * @phpstan-type Build array{summaries: string, files: int, statistics: array{walks: int, contexts: int, forks: int}, workerFailures: int, redone: int, errorOutput: string}
 */
final class ParallelBuildTest extends TestCase
{

	private const Root = __DIR__ . '/../..';

	private string $directory;

	protected function setUp(): void
	{
		if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
			self::markTestSkipped('Forking needs the pcntl and posix extensions.');
		}

		$this->directory = TempDirectory::inProject('parallel');
	}

	protected function tearDown(): void
	{
		if (!isset($this->directory) || !is_dir($this->directory)) {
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

	public function testWorkersBuildTheSameSummariesAsOneProcessOnTheFixtures(): void
	{
		$fixtures = glob(self::Root . '/tests/{Unit/*,Integration}/Fixtures', GLOB_BRACE | GLOB_ONLYDIR);
		self::assertNotFalse($fixtures);
		$this->assertSameBuild(array_map(static fn (string $path): string => (string) realpath($path), $fixtures));
	}

	public function testWorkersBuildTheSameSummariesAsOneProcessOnASyntheticTree(): void
	{
		SyntheticTree::generate($this->directory . '/tree', 8, 6);
		$this->assertSameBuild([(string) realpath($this->directory . '/tree')]);
	}

	/**
	 * @param list<string> $paths
	 */
	private function assertSameBuild(array $paths): void
	{
		$sequential = $this->build('sequential', '1', $paths);
		$parallel = $this->build('parallel', '4', $paths);

		self::assertSame(0, $sequential['statistics']['forks']);
		self::assertGreaterThan(0, $parallel['statistics']['forks']);
		self::assertGreaterThan(10, $sequential['files']);
		self::assertSame($sequential['summaries'], $parallel['summaries']);
		self::assertSame($sequential['statistics']['walks'], $parallel['statistics']['walks']);
		self::assertSame($sequential['statistics']['contexts'], $parallel['statistics']['contexts']);
	}

	public function testARebuildForksOnlyForTheWalksTheCacheDoesNotHold(): void
	{
		SyntheticTree::generate($this->directory . '/tree', 8, 6);
		$paths = [(string) realpath($this->directory . '/tree')];
		$cold = $this->build('warm', '4', $paths);
		file_put_contents($this->directory . '/tree/page_0.php', "echo 'edited';\n", FILE_APPEND);
		$rebuilt = $this->build('warm', '4', $paths);

		self::assertGreaterThan(0, $cold['statistics']['forks']);
		self::assertSame(1, $rebuilt['statistics']['walks']);
		self::assertSame(0, $rebuilt['statistics']['forks'], 'one page left to walk, in the main process');
		self::assertSame($this->build('sequential', '1', $paths)['summaries'], $rebuilt['summaries']);
	}

	/**
	 * @return iterable<string, array{string}>
	 */
	public static function provideFaults(): iterable
	{
		yield 'a worker killed by SIGSEGV' => ['segv'];
		yield 'a worker killed by SIGKILL' => ['kill'];
		yield 'a worker exiting with a non-zero status' => ['exit'];
		yield 'a worker writing a truncated result' => ['truncate'];
		yield 'every worker killed by SIGSEGV' => ['all'];
	}

	/**
	 * @dataProvider provideFaults
	 */
	public function testTheWalksOfAFailedWorkerRunInAnotherAndThenInTheMainProcess(string $fault): void
	{
		$fixtures = glob(self::Root . '/tests/{Unit/*,Integration}/Fixtures', GLOB_BRACE | GLOB_ONLYDIR);
		self::assertNotFalse($fixtures);
		$paths = array_map(static fn (string $path): string => (string) realpath($path), $fixtures);
		$sequential = $this->build('sequential', '1', $paths);
		$failing = $this->build('failing', '4', [...$paths, '--fault=' . $fault]);

		self::assertSame($sequential['summaries'], $failing['summaries']);
		self::assertSame($sequential['statistics']['contexts'], $failing['statistics']['contexts']);
		self::assertGreaterThan(0, $failing['statistics']['forks']);
		self::assertGreaterThan(0, $failing['workerFailures']);
		self::assertStringContainsString('ran again in 1 worker(s)', $failing['errorOutput']);
		self::assertSame($fault === 'all', $failing['redone'] > 0);
		self::assertSame(
			1,
			preg_match_all(
				'~orisai/phpstan-spaghetti: (a forked worker|\\d+ forked workers) failed~',
				$failing['errorOutput'],
			),
			$failing['errorOutput'],
		);
		self::assertSame([], glob($this->directory . '/failing/orisai-spaghetti/workers/*'));
		self::assertSame([], glob($this->directory . '/failing/orisai-spaghetti/walks/*/*/*.ser.*'));
	}

	/**
	 * The build PHPStan's main process runs from the result-cache hook, without the number of workers forced: PHPStan's
	 * parallel.maximumNumberOfProcesses is 'auto', a string `min()` with the CPU cores takes for 0 on PHP 7.4.
	 */
	public function testTheDefaultBuildForks(): void
	{
		$cores = (int) shell_exec('nproc');
		if ($cores < 2) {
			self::markTestSkipped('Forking needs more than one CPU core.');
		}

		$paths = [(string) realpath(self::Root . '/tests/Integration/Fixtures/Cli')];
		$default = $this->build('default', '-', $paths);
		self::assertGreaterThan(0, $default['statistics']['forks']);
		self::assertSame($this->build('sequential', '1', $paths)['summaries'], $default['summaries']);
	}

	/**
	 * @param list<string> $paths
	 * @return Build
	 */
	private function build(string $name, string $workers, array $paths): array
	{
		$process = proc_open(
			[PHP_BINARY, __DIR__ . '/build-summaries.php', $this->directory . '/' . $name, $workers, ...$paths],
			[1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
			$pipes,
		);
		self::assertTrue(is_resource($process));
		$output = (string) stream_get_contents($pipes[1]);
		$errorOutput = (string) stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);
		self::assertSame(0, proc_close($process), $output . $errorOutput);

		/** @phpstan-var Build $result */
		$result = ['errorOutput' => $errorOutput] + (array) json_decode($output, true);

		return $result;
	}

}
