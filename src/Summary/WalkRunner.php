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
use function ini_set;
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
use function pcntl_get_last_error;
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
use const PCNTL_EINTR;
use const SIGKILL;
use const STDERR;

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

	/** @var list<string> */
	private array $workerFailures = [];

	private int $redone = 0;

	/** @var (callable(string): void)|null */
	private $notify = null;

	/** @var (callable(string, int, string): void)|null */
	private $workerFault = null;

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
	 * @return list<string>
	 */
	public function getWorkerFailures(): array
	{
		return $this->workerFailures;
	}

	public function getRedone(): int
	{
		return $this->redone;
	}

	/**
	 * @param callable(string): void $notify
	 */
	public function notifyWith(callable $notify): void
	{
		$this->notify = $notify;
	}

	/**
	 * @param (callable(string $file, int $worker, string $resultFile): void)|null $fault
	 */
	public function injectWorkerFault(?callable $fault): void
	{
		$this->workerFault = $fault;
	}

	/**
	 * Walks the files, several at once in forked processes when they may; the results are in the order of $files. The
	 * main process waits for the workers and walks again the files of those that failed.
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

		// Every worker takes the next file from the queue, the largest first, so a large file does not wait for others.
		$queue = self::largestFirst($files);
		$prefix = $this->directory . '/' . getmypid() . '-' . uniqid('', true);
		$counter = $prefix . '.next';
		file_put_contents($counter, '0');
		$children = [];
		$byProcess = [];
		$failures = [];
		try {
			for ($index = 1; $index <= $workers; $index++) {
				$pid = pcntl_fork();
				if ($pid === -1) {
					break;
				}

				if ($pid === 0) {
					$this->child($queue, $walk, $counter, $prefix . '-' . $index . '.ser', $index);
				}

				$children[$index] = $pid;
				$this->forks++;
			}
		} finally {
			foreach ($children as $index => $pid) {
				$failure = $this->collect($pid, $prefix . '-' . $index . '.ser', $byProcess, $index);
				if ($failure !== null) {
					$failures[] = $failure;
				}
			}

			@unlink($counter);
		}

		$found = [];
		$missing = [];
		foreach ($files as $file) {
			foreach ($byProcess as $processResults) {
				if (isset($processResults[$file])) {
					$found[$file] = $processResults[$file];

					continue 2;
				}
			}

			$missing[] = $file;
		}

		if ($failures !== []) {
			$this->reportFailures($failures, count($missing));
		}

		foreach ($missing as $file) {
			$found[$file] = $walk($file);
			$this->redone++;
		}

		$results = [];
		foreach ($files as $file) {
			$results[$file] = $found[$file];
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
	private function child(array $queue, callable $walk, string $counter, string $resultFile, int $index): void
	{
		// Siblings populating the shared OPcache at once corrupt their heaps (PHPStan's restart enables it on CLI); what
		// the main process cached before the fork stays in use.
		ini_set('opcache.enable', '0');

		$fault = $this->workerFault;
		if ($fault !== null) {
			$walk = static function (string $file) use ($walk, $fault, $index, $resultFile): array {
				$fault($file, $index, $resultFile);

				return $walk($file);
			};
		}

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
		do {
			$reaped = pcntl_waitpid($pid, $status);
		} while ($reaped === -1 && pcntl_get_last_error() === PCNTL_EINTR);

		$contents = is_file($resultFile) ? @file_get_contents($resultFile) : false;
		@unlink($resultFile);
		@unlink($resultFile . '.tmp');
		$data = $contents !== false ? @unserialize($contents, ['allowed_classes' => false]) : false;
		if (is_array($data) && isset($data['results']) && is_array($data['results'])) {
			/** @var array<string, array<mixed>> $results */
			$results = $data['results'];
			$byProcess[$index] = $results;
			$this->workerPeak = max($this->workerPeak, is_int($data['peak'] ?? null) ? $data['peak'] : 0);

			return null;
		}

		if (is_array($data) && isset($data['error']) && is_string($data['error'])) {
			return sprintf('worker %d: %s', $index, $data['error']);
		}

		$status = is_int($status) ? $status : 0;
		$how = pcntl_wifexited($status)
			? 'exited with status ' . pcntl_wexitstatus($status)
			: (pcntl_wifsignaled($status) ? 'was killed by signal ' . pcntl_wtermsig($status) : 'stopped');

		return sprintf('worker %d %s without a result', $index, $how);
	}

	/**
	 * @param non-empty-list<string> $failures
	 */
	private function reportFailures(array $failures, int $redone): void
	{
		$first = $this->workerFailures === [];
		foreach ($failures as $failure) {
			$this->workerFailures[] = $failure;
		}

		if (!$first) {
			return;
		}

		$message = sprintf(
			"orisai/phpstan-spaghetti: %s (%s); the main process redid the %d file(s) left without a result.\n",
			count($failures) === 1 ? 'a summary worker failed' : count($failures) . ' summary workers failed',
			implode('; ', $failures),
			$redone,
		);
		if ($this->notify !== null) {
			($this->notify)($message);
		} else {
			fwrite(STDERR, $message);
		}
	}

}
