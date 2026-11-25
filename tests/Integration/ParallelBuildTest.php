<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Integration;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use function array_map;
use function fclose;
use function function_exists;
use function getmypid;
use function glob;
use function is_dir;
use function is_resource;
use function json_decode;
use function proc_close;
use function proc_open;
use function realpath;
use function rmdir;
use function shell_exec;
use function stream_get_contents;
use function unlink;
use const GLOB_BRACE;
use const GLOB_ONLYDIR;
use const PHP_BINARY;

final class ParallelBuildTest extends TestCase
{

	private const Root = __DIR__ . '/../..';

	private string $directory;

	protected function setUp(): void
	{
		if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
			self::markTestSkipped('Forking needs the pcntl and posix extensions.');
		}

		$this->directory = self::Root . '/var/tests/parallel-' . getmypid();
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

	/**
	 * The build PHPStan's main process runs from the result-cache hook, without the workers configured: PHPStan's
	 * parallel.maximumNumberOfProcesses is 'auto', which once resolved to a single process on PHP 7.4.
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
	 * @return array{summaries: string, files: int, statistics: array{walks: int, contexts: int, forks: int}}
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

		/** @var array{summaries: string, files: int, statistics: array{walks: int, contexts: int, forks: int}} $result */
		$result = json_decode($output, true);

		return $result;
	}

}
