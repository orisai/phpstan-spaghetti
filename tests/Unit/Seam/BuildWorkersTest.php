<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Seam;

use OriPhpstan\Spaghetti\Includes\IncludeGraph;
use OriPhpstan\Spaghetti\Includes\IncludeSite;
use OriPhpstan\Spaghetti\Seam\BuildJob;
use OriPhpstan\Spaghetti\Seam\BuildWorkers;
use OriPhpstan\Trace\Support\ForkedRunner;
use OriPhpstan\Trace\Support\SpawnedJob;
use OriPhpstan\Trace\Support\SpawnedRunner;
use PhpParser\Node\Expr\Include_;
use PHPStan\Process\CpuCoreCounter;
use PHPStan\Testing\PHPStanTestCase;
use Tests\OriPhpstan\Spaghetti\Toolkit\TempDirectory;
use function basename;
use function explode;
use function function_exists;
use function getmypid;
use function is_dir;
use function rmdir;

final class BuildWorkersTest extends PHPStanTestCase
{

	private const Large = __FILE__;

	private const Small = __DIR__ . '/../../bootstrap.php';

	private const Missing = __DIR__ . '/missing.php';

	private string $directory;

	protected function setUp(): void
	{
		parent::setUp();
		$this->directory = TempDirectory::inProject('build-workers');
	}

	protected function tearDown(): void
	{
		if (is_dir($this->directory)) {
			rmdir($this->directory);
		}
	}

	public function testTheMainProcessRunsTheLargestFileFirstWithoutWorkers(): void
	{
		$job = new class implements SpawnedJob {

			/** @var list<string> */
			public array $ran = [];

			/**
			 * @return array{string, string}
			 */
			public function run(string $job): array
			{
				[$kind, $state, $file] = explode("\0", $job, 3);
				$this->ran[] = $kind . ' ' . $state . basename($file);

				return [$kind, basename($file)];
			}

		};
		$workers = $this->workers(1, $job);

		self::assertSame(
			[
				self::Small => [BuildJob::Walk, 'bootstrap.php'],
				self::Missing => [BuildJob::Walk, 'missing.php'],
				self::Large => [BuildJob::Walk, 'BuildWorkersTest.php'],
			],
			$workers->run(BuildJob::Walk, [self::Small, self::Missing, self::Large], static fn (): array => []),
		);
		self::assertSame(['walk BuildWorkersTest.php', 'walk bootstrap.php', 'walk missing.php'], $job->ran);
		self::assertSame(0, $workers->getForks());
		self::assertSame(0, $workers->getSpawns());
	}

	public function testAFileRunsBeforeALargerOneWhenItAloneIncludesTheLargest(): void
	{
		$job = new class implements SpawnedJob {

			/** @var list<string> */
			public array $ran = [];

			public function run(string $job): string
			{
				return $this->ran[] = basename(explode("\0", $job, 3)[2]);
			}

		};
		$included = __DIR__ . '/../Summary/WalkCacheTest.php';
		$graph = new IncludeGraph([
			self::Large => [self::including(self::Large, self::Small)],
			self::Missing => [self::including(self::Missing, $included)],
			$included => [self::including($included, self::Missing), self::including($included, null)],
		]);

		$this->workers(1, $job)->run(BuildJob::Walk, [self::Large, self::Small, self::Missing], null, $graph);
		self::assertSame(['missing.php', 'BuildWorkersTest.php', 'bootstrap.php'], $job->ran);
	}

	public function testForkedWorkersRunTheFilesWhereThisProcessCanFork(): void
	{
		if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
			self::markTestSkipped('Forking needs the pcntl and posix extensions.');
		}

		$parent = getmypid();
		$job = new class ($parent) implements SpawnedJob {

			/** @var int|false */
			private $parent;

			/**
			 * @param int|false $parent
			 */
			public function __construct($parent)
			{
				$this->parent = $parent;
			}

			/**
			 * @return array{string, bool}
			 */
			public function run(string $job): array
			{
				return [basename(explode("\0", $job, 3)[2]), getmypid() !== $this->parent];
			}

		};
		$workers = $this->workers(2, $job);

		self::assertSame(
			[self::Small => ['bootstrap.php', true], self::Large => ['BuildWorkersTest.php', true]],
			$workers->run(BuildJob::Facts, [self::Small, self::Large]),
		);
		self::assertSame(2, $workers->getForks());
		self::assertSame(0, $workers->getSpawns());
		self::assertSame([], $workers->getWorkerFailures());
	}

	private static function including(string $file, ?string $target): IncludeSite
	{
		$targets = $target !== null ? [$target] : null;

		return new IncludeSite($file, 1, Include_::TYPE_INCLUDE, false, false, $targets, 0);
	}

	private function workers(int $processes, SpawnedJob $job): BuildWorkers
	{
		$cpuCoreCounter = self::getContainer()->getByType(CpuCoreCounter::class);
		$directory = $this->directory;

		return new BuildWorkers(
			new ForkedRunner($processes, 'auto', $cpuCoreCounter, $directory, 'orisai/phpstan-spaghetti'),
			SpawnedRunner::create(
				$processes,
				'auto',
				$cpuCoreCounter,
				$directory,
				'orisai/phpstan-spaghetti',
				self::getContainer(),
			),
			$job,
			$directory,
		);
	}

}
