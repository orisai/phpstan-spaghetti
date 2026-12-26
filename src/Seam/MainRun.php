<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Seam;

use function count;
use function explode;
use function file_get_contents;
use function file_put_contents;
use function filemtime;
use function function_exists;
use function getmypid;
use function glob;
use function is_array;
use function is_dir;
use function is_string;
use function mkdir;
use function posix_getppid;
use function preg_match;
use function register_shutdown_function;
use function serialize;
use function strrpos;
use function substr;
use function time;
use function unlink;
use function unserialize;

/**
 * What PHPStan's main process tells the workers it spawns about the summaries, in a file named by its process id.
 *
 * @phpstan-type Checked array{path: string, identity: string}
 */
final class MainRun
{

	private const KeptSeconds = 86_400;

	private string $directory;

	public function __construct(string $directory)
	{
		$this->directory = $directory;
	}

	/**
	 * @param Checked $checked
	 */
	public function publish(array $checked): void
	{
		$pid = getmypid();
		$path = $this->directory . '/' . $pid;
		if (
			(!is_dir($this->directory) && !@mkdir($this->directory, 0777, true))
			|| @file_put_contents($path, serialize($checked + ['started' => self::startOf((int) $pid)])) === false
		) {
			return; // @codeCoverageIgnore IO: the workers check the summaries themselves
		}

		$others = glob($this->directory . '/*');
		foreach ($others !== false ? $others : [] as $other) {
			$modified = @filemtime($other);
			if ($modified !== false && $modified < time() - self::KeptSeconds) {
				@unlink($other);
			}
		}

		// A forked worker runs the shutdown functions too.
		register_shutdown_function(static function () use ($path, $pid): void {
			// @codeCoverageIgnoreStart runs in a shutdown function after the coverage recorder's
			if (getmypid() === $pid) {
				@unlink($path);
			}

			// @codeCoverageIgnoreEnd
		});
	}

	/**
	 * What the main process published, in a worker it spawned.
	 *
	 * @return Checked|null
	 */
	public function ofMain(): ?array
	{
		if (!self::isWorker($_SERVER['argv'] ?? null)) {
			return null;
		}

		// PHPStan starts a worker through a shell or not.
		$parent = self::parentOf(null);
		$checked = $parent !== null ? $this->read($parent) : null;
		$shellOf = $checked === null && $parent !== null ? self::parentOf($parent) : null;

		return $checked ?? ($shellOf !== null ? $this->read($shellOf) : null);
	}

	/**
	 * @return Checked|null
	 */
	private function read(int $pid): ?array
	{
		$contents = @file_get_contents($this->directory . '/' . $pid);
		$checked = $contents !== false ? @unserialize($contents, ['allowed_classes' => false]) : null;

		// The file of a killed process whose id the system gave to another one is of neither.
		return is_array($checked)
			&& is_string($checked['path'] ?? null)
			&& is_string($checked['identity'] ?? null)
			&& ($checked['started'] ?? null) === self::startOf($pid)
			? ['path' => $checked['path'], 'identity' => $checked['identity']]
			: null;
	}

	/**
	 * Whether the arguments are PHPStan's worker command, which requires the port and the identifier of its main process.
	 *
	 * @param mixed $arguments
	 */
	private static function isWorker($arguments): bool
	{
		if (!is_array($arguments) || ($arguments[1] ?? null) !== 'worker') {
			return false;
		}

		$options = [];
		foreach ($arguments as $argument) {
			if ($argument === '--') {
				break;
			}

			if (is_string($argument) && preg_match('~^--(port|identifier)(?:=|$)~', $argument, $match) === 1) {
				$options[$match[1]] = true;
			}
		}

		return count($options) === 2;
	}

	/**
	 * @param int|null $pid null for this process
	 * @return int|null null where the system does not tell
	 */
	private static function parentOf(?int $pid): ?int
	{
		if ($pid === null && function_exists('posix_getppid')) {
			return posix_getppid();
		}

		$parent = self::statusOf($pid ?? 'self')[1] ?? null;

		return $parent !== null ? (int) $parent : null;
	}

	/**
	 * @return string|null when the process started, null where the system does not tell
	 */
	private static function startOf(int $pid): ?string
	{
		return self::statusOf($pid)[19] ?? null;
	}

	/**
	 * @param int|string $process
	 * @return list<string> the fields of `/proc/<pid>/stat` after the name
	 */
	private static function statusOf($process): array
	{
		$stat = @file_get_contents('/proc/' . $process . '/stat');
		$end = $stat !== false ? strrpos($stat, ') ') : false;

		return $stat !== false && $end !== false ? explode(' ', substr($stat, $end + 2)) : [];
	}

}
