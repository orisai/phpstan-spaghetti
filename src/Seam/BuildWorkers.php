<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Seam;

use OriPhpstan\Spaghetti\Includes\IncludeGraph;
use OriPhpstan\Trace\Support\ForkedRunner;
use OriPhpstan\Trace\Support\SpawnedJob;
use OriPhpstan\Trace\Support\SpawnedRunner;
use function array_keys;
use function array_merge;
use function array_pop;
use function count;
use function file_put_contents;
use function filesize;
use function getmypid;
use function is_dir;
use function is_file;
use function mkdir;
use function serialize;
use function sha1;
use function uksort;
use function unlink;

/**
 * Runs the files of a step of the summary build (BuildJob), the largest first: in forked processes (ForkedRunner), in
 * spawned subprocesses where this process cannot fork (SpawnedRunner), or here when too few for their boots.
 */
final class BuildWorkers
{

	/**
	 * The fewest files with missing facts a spawned worker's boot is worth.
	 */
	private const FactsPerSpawnedWorker = 512;

	/**
	 * The fewest pages to walk a spawned worker's boot is worth.
	 */
	private const WalksPerSpawnedWorker = 32;

	private ForkedRunner $forked;

	private SpawnedRunner $spawned;

	private SpawnedJob $job;

	private string $directory;

	private int $factsPerSpawnedWorker;

	private int $walksPerSpawnedWorker;

	public function __construct(
		ForkedRunner $forked,
		SpawnedRunner $spawned,
		SpawnedJob $job,
		string $directory,
		int $factsPerSpawnedWorker = self::FactsPerSpawnedWorker,
		int $walksPerSpawnedWorker = self::WalksPerSpawnedWorker
	)
	{
		$this->forked = $forked;
		$this->spawned = $spawned;
		$this->job = $job;
		$this->directory = $directory;
		$this->factsPerSpawnedWorker = $factsPerSpawnedWorker;
		$this->walksPerSpawnedWorker = $walksPerSpawnedWorker;
	}

	public function getForks(): int
	{
		return $this->forked->getForks();
	}

	public function getSpawns(): int
	{
		return $this->spawned->getSpawns();
	}

	/**
	 * @return list<string>
	 */
	public function getWorkerFailures(): array
	{
		return array_merge($this->forked->getWorkerFailures(), $this->spawned->getWorkerFailures());
	}

	public function getRedone(): int
	{
		return $this->forked->getRedone() + $this->spawned->getRedone();
	}

	/**
	 * @param (callable(string $job, int $worker, string $resultFile): void)|null $fault
	 */
	public function injectWorkerFault(?callable $fault): void
	{
		$this->forked->injectWorkerFault($fault);
	}

	/**
	 * @param BuildJob::* $kind
	 * @param list<string> $files
	 * @param (callable(): array<mixed>)|null $state the state a spawned worker starts from (BuildJob), which a forked
	 *     one inherits
	 * @param IncludeGraph|null $graph given where a job runs what its file includes too
	 * @return array<string, mixed> the results of the files, in their order
	 */
	public function run(string $kind, array $files, ?callable $state = null, ?IncludeGraph $graph = null): array
	{
		$job = $this->job;
		$queue = self::largestFirst($files, $graph);
		$found = [];
		if ($this->forked->getWorkers() > 1) {
			$found = $this->forked->run(
				$queue,
				static fn (string $file) => $job->run(BuildJob::name($kind, '', $file)),
				$this->forked->getWorkers(),
			);
		} else {
			$workers = $this->spawned->workersFor(
				count($files),
				$kind === BuildJob::Facts ? $this->factsPerSpawnedWorker : $this->walksPerSpawnedWorker,
			);
			if ($workers > 1) {
				$found = $this->spawn($kind, $queue, $state, $workers);
			} else {
				foreach ($queue as $file) {
					$found[$file] = $job->run(BuildJob::name($kind, '', $file));
				}
			}
		}

		$results = [];
		foreach ($files as $file) {
			$results[$file] = $found[$file];
		}

		return $results;
	}

	/**
	 * Runs jobs that need the memory of this process: in forked processes, or here where it cannot fork.
	 *
	 * @template T
	 * @param list<string> $jobs
	 * @param callable(string): T $run
	 * @return array<string, T>
	 */
	public function runForked(array $jobs, callable $run): array
	{
		return $this->forked->run($jobs, $run, $this->forked->getWorkers());
	}

	/**
	 * @param BuildJob::* $kind
	 * @param list<string> $queue
	 * @param (callable(): array<mixed>)|null $state
	 * @return array<string, mixed>
	 */
	private function spawn(string $kind, array $queue, ?callable $state, int $workers): array
	{
		$snapshot = '';
		if ($state !== null) {
			if (!is_dir($this->directory)) {
				@mkdir($this->directory, 0777, true);
			}

			$contents = serialize($state());
			$snapshot = $this->directory . '/' . sha1(getmypid() . "\0" . $contents) . '.state';
			file_put_contents($snapshot, $contents);
		}

		try {
			$names = [];
			foreach ($queue as $file) {
				$names[] = BuildJob::name($kind, $snapshot, $file);
			}

			$results = $this->spawned->run($names, $this->job, $workers);
		} finally {
			if ($snapshot !== '') {
				@unlink($snapshot);
			}
		}

		$found = [];
		foreach ($queue as $index => $file) {
			$found[$file] = $results[$names[$index]];
		}

		return $found;
	}

	/**
	 * The files by their size, that of the files they include and no larger file does added.
	 *
	 * @param list<string> $files
	 * @return list<string>
	 */
	private static function largestFirst(array $files, ?IncludeGraph $graph): array
	{
		$sizes = [];
		foreach ($files as $file) {
			$sizes[$file] = self::size($file);
		}

		$sizes = self::sorted($sizes);
		if ($graph === null) {
			return array_keys($sizes);
		}

		$reached = $sizes;
		foreach ($sizes as $file => $_) {
			$left = [$file];
			while ($left !== []) {
				foreach ($graph->getSitesIn(array_pop($left)) as $site) {
					foreach ($site->targets ?? [] as $target) {
						if (!isset($reached[$target])) {
							$reached[$target] = self::size($target);
							$sizes[$file] += $reached[$target];
							$left[] = $target;
						}
					}
				}
			}
		}

		return array_keys(self::sorted($sizes));
	}

	private static function size(string $file): int
	{
		return is_file($file) ? (int) filesize($file) : 0;
	}

	/**
	 * @param array<string, int> $sizes
	 * @return array<string, int>
	 */
	private static function sorted(array $sizes): array
	{
		uksort($sizes, static fn (string $a, string $b): int => [$sizes[$b], $a] <=> [$sizes[$a], $b]);

		return $sizes;
	}

}
