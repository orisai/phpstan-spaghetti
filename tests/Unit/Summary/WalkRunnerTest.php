<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Summary;

use LogicException;
use OriPhpstan\Spaghetti\Summary\WalkRunner;
use PHPStan\Process\CpuCoreCounter;
use PHPStan\Testing\PHPStanTestCase;
use RuntimeException;
use function array_keys;
use function function_exists;
use function getmypid;
use function max;
use function min;
use function strlen;
use function substr;
use function usleep;

final class WalkRunnerTest extends PHPStanTestCase
{

	private const Large = __FILE__;

	private const Small = __DIR__ . '/../../bootstrap.php';

	protected function setUp(): void
	{
		parent::setUp();
		if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
			self::markTestSkipped('Forking needs the pcntl and posix extensions.');
		}
	}

	public function testResultsComeInTheOrderOfTheFiles(): void
	{
		$results = $this->runner()->run(
			[self::Small, self::Large],
			self::walker(static fn (string $file): array => self::walk(
				$file . ' child',
			)),
		);

		self::assertSame([self::Small, self::Large], array_keys($results));
		self::assertSame(
			[' parent', ' child'],
			[
				substr($results[self::Large]['includeType'], strlen(self::Large)),
				substr($results[self::Small]['includeType'], strlen(self::Small)),
			],
		);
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

	public function testAnExceptionInAWorkerFailsTheBuild(): void
	{
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage(self::Small . ' have no summary. Worker 1: LogicException: Broken walk');

		$this->runner()->run([self::Small, self::Large], self::walker(static function (): array {
			throw new LogicException('Broken walk');
		}));
	}

	public function testAWorkerEndingWithoutAResultFailsTheBuild(): void
	{
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage(self::Small . ' have no summary. Worker 1 exited with status 3 without a result');

		$this->runner()->run([self::Small, self::Large], self::walker(static function (): array {
			exit(3);
		}));
	}

	/**
	 * The main process takes the largest file and waits, so that the worker takes the other one.
	 *
	 * @param callable(string): array{exit: null, includeType: string, sites: array{}, consumed: list<string>} $inWorker
	 * @return callable(string): array{exit: null, includeType: string, sites: array{}, consumed: list<string>}
	 */
	private static function walker(callable $inWorker): callable
	{
		$parent = getmypid();

		return static function (string $file) use ($parent, $inWorker): array {
			if (getmypid() !== $parent) {
				return $inWorker($file);
			}

			usleep(500_000);

			return self::walk($file . ' parent');
		};
	}

	private function runner(): WalkRunner
	{
		$tmpDir = self::getContainer()->getParameter('tmpDir');
		self::assertIsString($tmpDir);

		return new WalkRunner(self::getContainer(), 2, $tmpDir);
	}

	/**
	 * @return array{exit: null, includeType: string, sites: array{}, consumed: list<string>}
	 */
	private static function walk(string $includeType): array
	{
		return ['exit' => null, 'includeType' => $includeType, 'sites' => [], 'consumed' => []];
	}

}
