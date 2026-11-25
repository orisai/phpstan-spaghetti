<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Summary;

use PHPStan\DependencyInjection\Container;
use PHPStan\Process\CpuCoreCounter;
use RuntimeException;
use Throwable;
use function array_keys;
use function array_map;
use function count;
use function explode;
use function fclose;
use function fflush;
use function file_get_contents;
use function file_put_contents;
use function filesize;
use function flock;
use function fopen;
use function ftruncate;
use function function_exists;
use function fwrite;
use function get_class;
use function getmypid;
use function implode;
use function in_array;
use function ini_get;
use function is_array;
use function is_dir;
use function is_file;
use function is_int;
use function is_string;
use function max;
use function memory_get_peak_usage;
use function min;
use function mkdir;
use function pcntl_fork;
use function pcntl_waitpid;
use function pcntl_wexitstatus;
use function pcntl_wifexited;
use function pcntl_wifsignaled;
use function pcntl_wtermsig;
use function posix_kill;
use function rename;
use function rewind;
use function serialize;
use function sprintf;
use function stream_get_contents;
use function trim;
use function uksort;
use function uniqid;
use function unlink;
use function unserialize;
use const LOCK_EX;
use const LOCK_UN;
use const SIGKILL;

final class WalkRunner
{

	// PHPStan\Parallel\Scheduler's cap of maximumNumberOfProcesses: auto.
	private const AutoProcessesLimit = 20;

	private Container $container;

	private ?int $workers;

	private string $directory;

	private ?int $resolvedWorkers = null;

	private int $forks = 0;

	private int $workerPeak = 0;

	public function __construct(Container $container, ?int $workers, string $cacheDirectory)
	{
		$this->container = $container;
		$this->workers = $workers;
		$this->directory = $cacheDirectory . '/orisai-spaghetti/workers';
	}

	public function getWorkers(): int
	{
		if ($this->resolvedWorkers !== null) {
			return $this->resolvedWorkers;
		}

		if (!self::canFork()) {
			return $this->resolvedWorkers = 1;
		}

		if ($this->workers !== null) {
			return $this->resolvedWorkers = max(1, $this->workers);
		}

		/** @var array{maximumNumberOfProcesses?: int|string} $parallel */
		$parallel = $this->container->getParameter('parallel');
		$maximum = $parallel['maximumNumberOfProcesses'] ?? self::AutoProcessesLimit;

		// 'auto' (PHPStan's default) is a string: min() of an int and 'auto' is 0 on PHP 7.4.
		return $this->resolvedWorkers = max(1, min(
			$this->container->getByType(CpuCoreCounter::class)->getNumberOfCpuCores(),
			is_int($maximum) ? $maximum : self::AutoProcessesLimit,
		));
	}

	public function getForks(): int
	{
		return $this->forks;
	}

	public function getWorkerPeak(): int
	{
		return $this->workerPeak;
	}

	/**
	 * Walks the files, several at once in forked processes when they may; the results are in the order of $files.
	 *
	 * @template T of array<mixed>
	 * @param list<string> $files
	 * @param callable(string): T $walk
	 * @return array<string, T>
	 */
	public function run(array $files, callable $walk): array
	{
		$workers = min($this->getWorkers(), count($files));
		if ($workers < 2) {
			$results = [];
			foreach ($files as $file) {
				$results[$file] = $walk($file);
			}

			return $results;
		}

		if (!is_dir($this->directory)) {
			@mkdir($this->directory, 0777, true);
		}

		// Every process takes the next file from the queue, the largest first, so a large file does not wait for others.
		$queue = self::largestFirst($files);
		$prefix = $this->directory . '/' . getmypid() . '-' . uniqid('', true);
		$counter = $prefix . '.next';
		file_put_contents($counter, '0');
		$children = [];
		$byProcess = [];
		$failures = [];
		try {
			for ($index = 1; $index < $workers; $index++) {
				$pid = pcntl_fork();
				if ($pid === -1) {
					break;
				}

				if ($pid === 0) {
					self::child($queue, $walk, $counter, $prefix . '-' . $index . '.ser');
				}

				$children[$index] = $pid;
				$this->forks++;
			}

			$byProcess[0] = self::drain($queue, $walk, $counter);
		} finally {
			foreach ($children as $index => $pid) {
				$failure = $this->collect($pid, $prefix . '-' . $index . '.ser', $byProcess, $index);
				if ($failure !== null) {
					$failures[] = $failure;
				}
			}

			@unlink($counter);
		}

		$results = [];
		$missing = [];
		foreach ($files as $file) {
			foreach ($byProcess as $processResults) {
				if (isset($processResults[$file])) {
					$results[$file] = $processResults[$file];

					continue 2;
				}
			}

			$missing[] = $file;
		}

		if ($failures !== [] || $missing !== []) {
			throw new RuntimeException(sprintf(
				'orisai/phpstan-spaghetti: a summary worker failed, %s have no summary. %s',
				implode(', ', $missing),
				implode(' ', $failures),
			));
		}

		/** @var array<string, T> $results */
		return $results;
	}

	private static function canFork(): bool
	{
		if (!function_exists('pcntl_fork') || !function_exists('pcntl_waitpid') || !function_exists('posix_kill')) {
			return false;
		}

		$disabled = array_map(
			static fn (string $name): string => trim($name),
			explode(',', (string) ini_get('disable_functions')),
		);

		return !in_array('pcntl_fork', $disabled, true)
			&& !in_array('pcntl_waitpid', $disabled, true)
			&& !in_array('posix_kill', $disabled, true);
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

	/**
	 * @param list<string> $queue
	 * @param callable(string): array<mixed> $walk
	 * @return array<string, array<mixed>>
	 */
	private static function drain(array $queue, callable $walk, string $counter): array
	{
		$results = [];
		while (($file = $queue[self::take($counter)] ?? null) !== null) {
			$results[$file] = $walk($file);
		}

		return $results;
	}

	private static function take(string $counter): int
	{
		$handle = fopen($counter, 'c+');
		if ($handle === false) {
			throw new RuntimeException(sprintf('orisai/phpstan-spaghetti: cannot open %s.', $counter));
		}

		try {
			flock($handle, LOCK_EX);
			$next = (int) stream_get_contents($handle);
			rewind($handle);
			ftruncate($handle, 0);
			fwrite($handle, (string) ($next + 1));
			fflush($handle);
			flock($handle, LOCK_UN);
		} finally {
			fclose($handle);
		}

		return $next;
	}

	/**
	 * @param list<string> $queue
	 * @param callable(string): array<mixed> $walk
	 * @return never
	 */
	private static function child(array $queue, callable $walk, string $counter, string $resultFile): void
	{
		try {
			$data = ['results' => self::drain($queue, $walk, $counter), 'peak' => memory_get_peak_usage(true)];
		} catch (Throwable $e) {
			$data = ['error' => sprintf(
				'%s: %s in %s:%d',
				get_class($e),
				$e->getMessage(),
				$e->getFile(),
				$e->getLine(),
			)];
		}

		$temporary = $resultFile . '.tmp';
		if (@file_put_contents($temporary, serialize($data)) !== false) {
			@rename($temporary, $resultFile);
		}

		// Ends the copy of the main process without its shutdown functions and destructors.
		posix_kill((int) getmypid(), SIGKILL);

		exit(1);
	}

	/**
	 * @param array<int, array<string, array<mixed>>> $byProcess
	 */
	private function collect(int $pid, string $resultFile, array &$byProcess, int $index): ?string
	{
		pcntl_waitpid($pid, $status);
		$contents = is_file($resultFile) ? @file_get_contents($resultFile) : false;
		@unlink($resultFile);
		$data = $contents !== false ? @unserialize($contents, ['allowed_classes' => false]) : false;
		if (is_array($data) && isset($data['results']) && is_array($data['results'])) {
			/** @var array<string, array<mixed>> $results */
			$results = $data['results'];
			$byProcess[$index] = $results;
			$this->workerPeak = max($this->workerPeak, is_int($data['peak'] ?? null) ? $data['peak'] : 0);

			return null;
		}

		if (is_array($data) && isset($data['error']) && is_string($data['error'])) {
			return sprintf('Worker %d: %s', $index, $data['error']);
		}

		$status = is_int($status) ? $status : 0;
		$how = pcntl_wifexited($status)
			? 'exited with status ' . pcntl_wexitstatus($status)
			: (pcntl_wifsignaled($status) ? 'was killed by signal ' . pcntl_wtermsig($status) : 'stopped');

		return sprintf('Worker %d %s without a result; its error output is above.', $index, $how);
	}

}
