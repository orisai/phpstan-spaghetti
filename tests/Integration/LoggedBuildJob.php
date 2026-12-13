<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Integration;

use OriPhpstan\Spaghetti\Seam\BuildJob;
use OriPhpstan\Trace\Support\SpawnedJob;
use OriPhpstan\Trace\Support\SpawnedRunner;
use RuntimeException;
use function basename;
use function explode;
use function file_get_contents;
use function file_put_contents;
use function getenv;
use function getmypid;
use function is_file;
use const FILE_APPEND;
use const LOCK_EX;

// Logs which process ran each job of the summary build (the main process, a worker forked from it, or a subprocess
// spawned by SpawnedRunner), and fails the spawned walk of one file when asked to.
final class LoggedBuildJob implements SpawnedJob
{

	public const Main = 'main';

	public const Forked = 'forked';

	public const Spawned = 'spawned';

	private SpawnedJob $job;

	private string $log;

	private ?string $failSpawnedOn;

	/** @var int|false */
	private $createdIn;

	public function __construct(SpawnedJob $job, string $log, ?string $failSpawnedOn = null)
	{
		$this->job = $job;
		$this->log = $log;
		$this->failSpawnedOn = $failSpawnedOn;
		$this->createdIn = getmypid();
	}

	/**
	 * @return list<array{string, string, string}> the process, the kind and the file's name, in the order they ran
	 */
	public static function read(string $log): array
	{
		if (!is_file($log)) {
			return [];
		}

		$lines = [];
		foreach (explode("\n", (string) file_get_contents($log)) as $line) {
			if ($line !== '') {
				[$origin, $kind, $file] = explode("\t", $line, 3);
				$lines[] = [$origin, $kind, $file];
			}
		}

		return $lines;
	}

	/**
	 * @return mixed
	 */
	public function run(string $job)
	{
		if (getenv(SpawnedRunner::ENVIRONMENT) !== false) {
			$origin = self::Spawned;
		} elseif (getmypid() !== $this->createdIn) {
			$origin = self::Forked;
		} else {
			$origin = self::Main;
		}

		[$kind, , $file] = explode("\0", $job, 3);
		file_put_contents($this->log, $origin . "\t" . $kind . "\t" . basename($file) . "\n", FILE_APPEND | LOCK_EX);
		if ($origin === self::Spawned && $kind === BuildJob::Walk && $this->failSpawnedOn === basename($file)) {
			throw new RuntimeException('Failed on purpose.');
		}

		return $this->job->run($job);
	}

}
