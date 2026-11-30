<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Summary;

use function array_keys;
use function array_slice;
use function array_values;
use function arsort;
use function basename;
use function count;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function filemtime;
use function flock;
use function fopen;
use function getmypid;
use function glob;
use function is_array;
use function is_dir;
use function is_file;
use function is_numeric;
use function microtime;
use function mkdir;
use function rename;
use function rmdir;
use function rsort;
use function serialize;
use function sha1;
use function sprintf;
use function strlen;
use function substr;
use function time;
use function touch;
use function uniqid;
use function unlink;
use function unserialize;
use const GLOB_BRACE;
use const GLOB_ONLYDIR;
use const LOCK_EX;
use const LOCK_UN;

/**
 * The walks of earlier builds and of the other workers of this one: a file per file and walk key, written whole
 * (rename), each key under a lock while it is looked up and walked, so that a context is walked once however many
 * workers reach it. A directory per walk salt (a generation): a walk of another salt can never be reused, so only the
 * generations of the last few configurations are kept. No file is shared between builds: each walked file's directory
 * names its file, each generation holds the time of its last build, so the directories are the index and pruning reads
 * them without a lock.
 *
 * @phpstan-type Entry array{consumed: list<array{string, Variables, string, string}>, walk: Context}
 * @phpstan-import-type Variables from FileSummary
 * @phpstan-import-type Context from SummaryBuilder
 */
final class WalkCache
{

	private const VariantsPerKey = 4;

	private const UnusedKeysPerFile = 64;

	private const KeptGenerations = 4;

	private const FileMarker = 'file';

	private const BuiltMarker = 'built';

	private string $root;

	private string $generation;

	private string $directory;

	private int $started;

	public function __construct(string $root, string $salt)
	{
		$this->root = $root;
		$this->generation = substr($salt, 0, 16);
		$this->directory = $root . '/' . $this->generation;
		$this->started = time();
		if (!is_dir($this->directory)) {
			@mkdir($this->directory, 0777, true);
		}

		self::write($this->directory . '/' . self::BuiltMarker, sprintf('%.6F', microtime(true)));
	}

	/**
	 * @return resource|null
	 */
	public function lock(string $file, string $key)
	{
		$directory = $this->directoryOf($file);
		if (!is_file($directory . '/' . self::FileMarker)) {
			@mkdir($directory, 0777, true);
			self::write($directory . '/' . self::FileMarker, $file);
		}

		$handle = @fopen($directory . '/' . $key . '.lock', 'c');
		if ($handle === false) {
			return null;
		}

		flock($handle, LOCK_EX);

		return $handle;
	}

	/**
	 * @param resource|null $handle
	 */
	public function unlock($handle): void
	{
		if ($handle === null) {
			return;
		}

		flock($handle, LOCK_UN);
		fclose($handle);
	}

	/**
	 * @return list<Entry> the walks under the key, the latest first
	 */
	public function get(string $file, string $key): array
	{
		$path = $this->path($file, $key);
		$contents = is_file($path) ? @file_get_contents($path) : false;
		$data = $contents !== false ? @unserialize($contents, ['allowed_classes' => false]) : null;
		/** @var list<Entry> $entries */
		$entries = is_array($data) && array_values($data) === $data ? $data : [];

		return $entries;
	}

	/**
	 * @param list<array{string, Variables, string, string}> $consumed
	 * @param Context $walk
	 */
	public function put(string $file, string $key, array $consumed, array $walk): void
	{
		$entries = [['consumed' => $consumed, 'walk' => $walk]];
		foreach ($this->get($file, $key) as $other) {
			if ($other['consumed'] !== $consumed && count($entries) < self::VariantsPerKey) {
				$entries[] = $other;
			}
		}

		self::write($this->path($file, $key), serialize($entries));
	}

	public function touch(string $file, string $key): void
	{
		@touch($this->path($file, $key));
	}

	/**
	 * Deletes the generations of all but the last few walk salts, the walks of files that no longer exist and the
	 * oldest walks no build used lately, and the locks. Each step is idempotent, so builds sharing the directory may
	 * run it at once.
	 */
	public function finish(): void
	{
		$kept = $this->keptGenerations();
		$directories = [];
		foreach ($kept as $generation) {
			$inGeneration = glob($this->root . '/' . $generation . '/*', GLOB_ONLYDIR);
			$directories = [...$directories, ...($inGeneration !== false ? $inGeneration : [])];
		}

		foreach ($directories as $directory) {
			$file = @file_get_contents($directory . '/' . self::FileMarker);
			if ($file === false || $file === '' || !is_file($file)) {
				// A file that no longer exists, or a directory a process killed before naming it left.
				if ($file !== false || (int) @filemtime($directory) < $this->started) {
					self::remove($directory);
				}

				continue;
			}

			// The locks, and the temporary files of the processes that died writing one.
			$leftovers = glob($directory . '/*.{lock,ser.*,' . self::FileMarker . '.*}', GLOB_BRACE);
			foreach ($leftovers !== false ? $leftovers : [] as $leftover) {
				@unlink($leftover);
			}

			$unused = [];
			$walks = glob($directory . '/*.ser');
			foreach ($walks !== false ? $walks : [] as $walk) {
				$modified = (int) @filemtime($walk);
				if ($modified < $this->started) {
					$unused[$walk] = $modified;
				}
			}

			arsort($unused);
			foreach (array_keys(array_slice($unused, self::UnusedKeysPerFile, null, true)) as $walk) {
				@unlink($walk);
			}
		}
	}

	/**
	 * The generations of the last walk salts, this build's first, by the time of their last build; deletes the others
	 * and whatever else the directory holds.
	 *
	 * @return list<string>
	 */
	private function keptGenerations(): array
	{
		$built = [];
		$entries = glob($this->root . '/*');
		foreach ($entries !== false ? $entries : [] as $entry) {
			$name = basename($entry);
			if ($name === $this->generation) {
				continue;
			}

			if (strlen($name) !== 16) {
				self::remove($entry);

				continue;
			}

			// A generation another build is creating has no time yet.
			$time = @file_get_contents($entry . '/' . self::BuiltMarker);
			if ($time === false || !is_numeric($time)) {
				if ((int) @filemtime($entry) < $this->started) {
					self::remove($entry);
				}

				continue;
			}

			$built[] = [(float) $time, $name];
		}

		rsort($built);
		$kept = [$this->generation];
		foreach ($built as [, $generation]) {
			if (count($kept) < self::KeptGenerations) {
				$kept[] = $generation;
			} else {
				self::remove($this->root . '/' . $generation);
			}
		}

		$leftovers = glob($this->directory . '/' . self::BuiltMarker . '.*');
		foreach ($leftovers !== false ? $leftovers : [] as $leftover) {
			@unlink($leftover);
		}

		return $kept;
	}

	private static function write(string $path, string $contents): void
	{
		$temporary = $path . '.' . getmypid() . '.' . uniqid();
		if (@file_put_contents($temporary, $contents) === false || !@rename($temporary, $path)) {
			@unlink($temporary);
		}
	}

	private static function remove(string $path): void
	{
		if (!is_dir($path)) {
			@unlink($path);

			return;
		}

		$entries = glob($path . '/{,.}[!.]*', GLOB_BRACE);
		foreach ($entries !== false ? $entries : [] as $entry) {
			self::remove($entry);
		}

		@rmdir($path);
	}

	private function directoryOf(string $file): string
	{
		return $this->directory . '/' . sha1($file);
	}

	private function path(string $file, string $key): string
	{
		return $this->directoryOf($file) . '/' . $key . '.ser';
	}

}
