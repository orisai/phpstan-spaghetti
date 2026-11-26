<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Summary;

use LogicException;
use OriPhpstan\Spaghetti\Summary\WalkRunner;
use PHPStan\Process\CpuCoreCounter;
use PHPStan\Testing\PHPStanTestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use function array_keys;
use function array_map;
use function array_slice;
use function array_values;
use function count;
use function extension_loaded;
use function file_put_contents;
use function function_exists;
use function getmypid;
use function glob;
use function ini_get;
use function is_dir;
use function max;
use function min;
use function pcntl_waitpid;
use function posix_kill;
use function preg_quote;
use function rmdir;
use function serialize;
use function sort;
use function substr;
use function uniqid;
use function unlink;
use function usleep;
use const SIGKILL;
use const SIGSEGV;
use const WNOHANG;

final class WalkRunnerTest extends PHPStanTestCase
{

	private const Large = __FILE__;

	private const Small = __DIR__ . '/../../bootstrap.php';

	private string $directory;

	/** @var list<string> */
	private array $notices = [];

	protected function setUp(): void
	{
		parent::setUp();
		if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
			self::markTestSkipped('Forking needs the pcntl and posix extensions.');
		}

		$this->directory = __DIR__ . '/../../../var/tests/runner-' . getmypid() . '-' . uniqid();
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

	public function testResultsComeInTheOrderOfTheFiles(): void
	{
		$runner = $this->runner(2);
		$results = $runner->run(
			[self::Small, self::Large],
			self::walker(static fn (string $file): array => self::walk(
				$file . ' child',
			)),
		);

		self::assertSame([
			self::Small => self::walk(self::Small . ' child'),
			self::Large => self::walk(self::Large . ' child'),
		], $results);
		self::assertSame(2, $runner->getForks());
		self::assertSame(0, $runner->getRedone());
		self::assertSame([], $runner->getWorkerFailures());
		self::assertSame([], $this->notices);
		$this->assertCleanedUp();
	}

	public function testWorkersLeaveTheSharedOpcacheAlone(): void
	{
		if (!extension_loaded('Zend OPcache')) {
			self::markTestSkipped('OPcache is not loaded.');
		}

		$parent = getmypid();
		$results = $this->runner(2)->run(
			[self::Small, self::Large],
			static fn (string $file): array => self::walk(
				(getmypid() === $parent ? 'parent ' : 'child ') . ini_get('opcache.enable'),
			),
		);

		self::assertSame([
			self::Small => self::walk('child 0'),
			self::Large => self::walk('child 0'),
		], $results);
		$this->assertCleanedUp();
	}

	public function testWorkersDefaultToPhpStansAutomaticProcessCount(): void
	{
		$tmpDir = self::getContainer()->getParameter('tmpDir');
		self::assertIsString($tmpDir);
		$parallel = self::getContainer()->getParameter('parallel');
		self::assertIsArray($parallel);
		self::assertSame('auto', $parallel['maximumNumberOfProcesses'] ?? null);

		$cores = self::getContainer()->getByType(CpuCoreCounter::class)->getNumberOfCpuCores();
		self::assertSame(
			max(1, min($cores, 20)),
			(new WalkRunner(self::getContainer(), null, $tmpDir))->getWorkers(),
		);
	}

	/**
	 * @return iterable<string, array{callable(string): array{exit: null, includeType: string, sites: array{}, consumed: list<string>}, string}>
	 */
	public static function provideFailingWorkers(): iterable
	{
		yield 'killed by SIGSEGV' => [
			static function (): array {
				posix_kill((int) getmypid(), SIGSEGV);
				usleep(5_000_000);

				return self::walk('never');
			},
			'~^worker \\d was killed by signal 11 without a result$~',
		];

		yield 'killed by SIGKILL' => [
			static function (): array {
				posix_kill((int) getmypid(), SIGKILL);
				usleep(5_000_000);

				return self::walk('never');
			},
			'~^worker \\d was killed by signal 9 without a result$~',
		];

		yield 'exiting with a non-zero status' => [
			static function (): array {
				exit(3);
			},
			'~^worker \\d exited with status 3 without a result$~',
		];

		yield 'throwing' => [
			static function (): array {
				throw new LogicException('Broken walk');
			},
			'~^worker \\d: LogicException: Broken walk in ' . preg_quote(__FILE__, '~') . ':\\d+$~',
		];
	}

	/**
	 * @param callable(string): array{exit: null, includeType: string, sites: array{}, consumed: list<string>} $inWorker
	 *
	 * @dataProvider provideFailingWorkers
	 */
	public function testTheFilesOfAFailedWorkerAreWalkedAgainInTheMainProcess(callable $inWorker, string $failure): void
	{
		$runner = $this->runner(2);
		$results = $runner->run([self::Small, self::Large], self::walker($inWorker));

		self::assertRedone($results, $runner);
		self::assertCount(1, $runner->getWorkerFailures());
		self::assertMatchesRegularExpression($failure, $runner->getWorkerFailures()[0]);
		self::assertSame([
			'orisai/phpstan-spaghetti: a summary worker failed (' . $runner->getWorkerFailures()[0]
			. '); the main process redid the ' . $runner->getRedone() . ' file(s) left without a result.' . "\n",
		], $this->notices);
		$this->assertCleanedUp();
	}

	public function testATruncatedResultIsWalkedAgainInTheMainProcess(): void
	{
		$runner = $this->runner(2);
		$runner->injectWorkerFault(static function (string $file, int $worker, string $resultFile): void {
			if ($file !== self::Small) {
				return;
			}

			file_put_contents($resultFile, substr(serialize(['results' => [$file => self::walk('truncated')]]), 0, 20));
			posix_kill((int) getmypid(), SIGKILL);
		});
		$results = $runner->run([self::Small, self::Large], self::walker(static fn (string $file): array => self::walk(
			$file . ' child',
		)));

		self::assertRedone($results, $runner);
		self::assertCount(1, $runner->getWorkerFailures());
		self::assertMatchesRegularExpression(
			'~^worker \\d was killed by signal 9 without a result$~',
			$runner->getWorkerFailures()[0],
		);
		$this->assertCleanedUp();
	}

	public function testTheMainProcessWalksEverythingWhenAllWorkersDie(): void
	{
		$files = self::files();
		$parent = getmypid();
		$runner = $this->runner(4);
		$results = $runner->run($files, static function (string $file) use ($parent): array {
			if (getmypid() !== $parent) {
				posix_kill((int) getmypid(), SIGSEGV);
				usleep(5_000_000);
			}

			return self::walk($file . ' parent');
		});

		self::assertSame($files, array_keys($results));
		self::assertSame(
			array_map(static fn (string $file): array => self::walk($file . ' parent'), $files),
			array_values($results),
		);
		self::assertSame(4, $runner->getForks());
		self::assertGreaterThanOrEqual(1, count($runner->getWorkerFailures()));
		self::assertSame(count($files), $runner->getRedone());
		self::assertCount(1, $this->notices);
		$this->assertCleanedUp();
	}

	public function testAFailureInTheMainProcessTooSurfacesWithItsOwnError(): void
	{
		$runner = $this->runner(2);
		try {
			$runner->run([self::Small, self::Large], static function (string $file): array {
				throw new LogicException('Broken walk of ' . $file);
			});
			self::fail('The walk did not fail.');
		} catch (LogicException $e) {
			self::assertSame('Broken walk of ' . self::Small, $e->getMessage());
		}

		$this->assertCleanedUp();
	}

	public function testAFailureIsReportedOncePerRunner(): void
	{
		$runner = $this->runner(2);
		$walker = self::walker(static function (): array {
			posix_kill((int) getmypid(), SIGKILL);
			usleep(5_000_000);

			return self::walk('never');
		});
		$runner->run([self::Small, self::Large], $walker);
		$runner->run([self::Small, self::Large], $walker);

		self::assertCount(2, $runner->getWorkerFailures());
		self::assertGreaterThanOrEqual(2, $runner->getRedone());
		self::assertCount(1, $this->notices);
		$this->assertCleanedUp();
	}

	/**
	 * A worker walks the small file with $inWorker; the larger one, taken first, holds its worker for a while, so that
	 * another worker usually takes the small one.
	 *
	 * @param callable(string): array{exit: null, includeType: string, sites: array{}, consumed: list<string>} $inWorker
	 * @return callable(string): array{exit: null, includeType: string, sites: array{}, consumed: list<string>}
	 */
	private static function walker(callable $inWorker): callable
	{
		$parent = getmypid();

		return static function (string $file) use ($parent, $inWorker): array {
			if (getmypid() === $parent) {
				return self::walk($file . ' parent');
			}

			if ($file === self::Small) {
				return $inWorker($file);
			}

			usleep(300_000);

			return self::walk($file . ' child');
		};
	}

	/**
	 * @param array<string, array{exit: null, includeType: string, sites: array{}, consumed: list<string>}> $results
	 */
	private static function assertRedone(array $results, WalkRunner $runner): void
	{
		self::assertSame([self::Small, self::Large], array_keys($results));
		self::assertSame(self::walk(self::Small . ' parent'), $results[self::Small]);
		self::assertContains(
			$results[self::Large],
			[self::walk(self::Large . ' child'), self::walk(self::Large . ' parent')],
		);
		$byParent = 0;
		foreach ($results as $file => $result) {
			$byParent += $result === self::walk($file . ' parent') ? 1 : 0;
		}

		self::assertSame($byParent, $runner->getRedone());
	}

	private function runner(int $workers): WalkRunner
	{
		$runner = new WalkRunner(self::getContainer(), $workers, $this->directory);
		$runner->notifyWith(function (string $notice): void {
			$this->notices[] = $notice;
		});

		return $runner;
	}

	private function assertCleanedUp(): void
	{
		self::assertSame([], glob($this->directory . '/orisai-spaghetti/workers/*'));
		self::assertSame(-1, pcntl_waitpid(-1, $status, WNOHANG), 'every worker is reaped');
	}

	/**
	 * @return list<string>
	 */
	private static function files(): array
	{
		$paths = [];
		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator(__DIR__ . '/Fixtures', RecursiveDirectoryIterator::SKIP_DOTS),
		);
		foreach ($iterator as $file) {
			if ($file instanceof SplFileInfo && $file->isFile()) {
				$paths[] = $file->getPathname();
			}
		}

		sort($paths);

		return array_slice($paths, 0, 8);
	}

	/**
	 * @return array{exit: null, includeType: string, sites: array{}, consumed: list<string>}
	 */
	private static function walk(string $includeType): array
	{
		return ['exit' => null, 'includeType' => $includeType, 'sites' => [], 'consumed' => []];
	}

}
