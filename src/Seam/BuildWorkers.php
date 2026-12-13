<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Seam;

use OriPhpstan\Trace\Support\ForkedRunner;
use OriPhpstan\Trace\Support\SpawnedJob;
use OriPhpstan\Trace\Support\SpawnedRunner;
use function array_keys;
use function array_merge;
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

// Runs the files of a step of the summary build (BuildJob) in processes forked from this one (the tracing core's
// ForkedRunner), or where this process cannot fork in subprocesses booting the configuration (SpawnedRunner), when
// there are enough files to be worth their boots; otherwise here. The largest files go first.
final class BuildWorkers
{

	// What a spawned worker's boot costs (about 0.5 s of CPU; for the walks also the include graph), counting what a file
	// costs more in a subprocess: facts 2.0 ms here and 2.3 ms in a subprocess, a page's walks 47 ms and 76 ms.
	private const FactsPerSpawnedWorker = 512;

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
	 * @param callable(string): void $notify
	 */
	public function notifyWith(callable $notify): void
	{
		$this->forked->notifyWith($notify);
		$this->spawned->notifyWith($notify);
	}

	/**
	 * @param (callable(string $job, int $worker, string $resultFile): void)|null $fault
	 */
	public function injectWorkerFault(?callable $fault): void
	{
		$this->forked->injectWorkerFault($fault);
	}

	// The results of the files, in their order. A spawned worker starts from the state $state returns (BuildJob), which
	// a forked one inherits.

	/**
	 * @param BuildJob::* $kind
	 * @param list<string> $files
	 * @param (callable(): array<mixed>)|null $state
	 * @return array<string, mixed>
	 */
	public function run(string $kind, array $files, ?callable $state = null): array
	{
		$job = $this->job;
		$queue = self::largestFirst($files);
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
	 * @param list<string> $files
	 * @return list<string>
	 */
	private static function largestFirst(array $files): array
	{
		$sizes = [];
		foreach ($files as $file) {
			$sizes[$file] = is_file($file) ? (int) filesize($file) : 0;
		}

		uksort($sizes, static fn (string $a, string $b): int => [$sizes[$b], $a] <=> [$sizes[$a], $b]);

		return array_keys($sizes);
	}

}
