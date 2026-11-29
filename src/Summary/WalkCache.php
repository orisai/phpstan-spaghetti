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
use function in_array;
use function is_array;
use function is_dir;
use function is_file;
use function is_string;
use function mkdir;
use function rename;
use function rmdir;
use function serialize;
use function sha1;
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
 * generations of the last few configurations are kept.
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
	}

	/**
	 * @return resource|null
	 */
	public function lock(string $file, string $key)
	{
		$directory = $this->directoryOf($file);
		if (!is_dir($directory)) {
			@mkdir($directory, 0777, true);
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

		$path = $this->path($file, $key);
		$temporary = $path . '.' . getmypid() . '.' . uniqid();
		if (@file_put_contents($temporary, serialize($entries)) !== false) {
			@rename($temporary, $path);
		}
	}

	public function touch(string $file, string $key): void
	{
		@touch($this->path($file, $key));
	}

	/**
	 * Deletes the generations of all but the last few walk salts, the walks of files that no longer exist and the
	 * oldest walks no build used lately, and the locks.
	 *
	 * @param list<string> $files
	 */
	public function finish(array $files): void
	{
		if (!is_dir($this->directory)) {
			@mkdir($this->directory, 0777, true);
		}

		// Builds of other processes sharing the directory read and rewrite the index too.
		$lock = @fopen($this->root . '/finish.lock', 'c');
		if ($lock !== false) {
			flock($lock, LOCK_EX);
		}

		try {
			$this->clean($files);
		} finally {
			if ($lock !== false) {
				flock($lock, LOCK_UN);
				fclose($lock);
			}
		}
	}

	/**
	 * @param list<string> $files
	 */
	private function clean(array $files): void
	{
		$kept = $this->keptGenerations();
		$entries = glob($this->root . '/*', GLOB_ONLYDIR);
		foreach ($entries !== false ? $entries : [] as $entry) {
			if (!in_array(basename($entry), $kept, true)) {
				self::remove($entry);
			}
		}

		$indexPath = $this->root . '/index';
		$contents = is_file($indexPath) ? @file_get_contents($indexPath) : false;
		$index = $contents !== false ? @unserialize($contents, ['allowed_classes' => false]) : [];
		/** @var array<string, string> $index */
		$index = is_array($index) ? $index : [];
		foreach ($files as $file) {
			$index[sha1($file)] = $file;
		}

		$directories = [];
		foreach ($kept as $generation) {
			$inGeneration = glob($this->root . '/' . $generation . '/*', GLOB_ONLYDIR);
			$directories = [...$directories, ...($inGeneration !== false ? $inGeneration : [])];
		}

		foreach ($directories as $directory) {
			$file = $index[basename($directory)] ?? null;
			// The locks, and the temporary files of the workers that died writing a walk.
			$leftovers = glob($directory . '/*.{lock,ser.*}', GLOB_BRACE);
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
			$stale = $file !== null && !is_file($file)
				? ($walks !== false ? $walks : [])
				: array_keys(array_slice($unused, self::UnusedKeysPerFile, null, true));
			foreach ($stale as $walk) {
				@unlink($walk);
			}

			if ($file !== null && !is_file($file)) {
				@rmdir($directory);
			}
		}

		foreach ($index as $hash => $file) {
			if (!is_file($file)) {
				unset($index[$hash]);
			}
		}

		$temporary = $indexPath . '.' . getmypid();
		if (@file_put_contents($temporary, serialize($index)) !== false) {
			@rename($temporary, $indexPath);
		}
	}

	/**
	 * The generations of the last walk salts, this build's first, as the order of their last builds keeps them.
	 *
	 * @return list<string>
	 */
	private function keptGenerations(): array
	{
		$path = $this->root . '/generations';
		$contents = is_file($path) ? @file_get_contents($path) : false;
		$generations = $contents !== false ? @unserialize($contents, ['allowed_classes' => false]) : [];
		$kept = [$this->generation];
		foreach (is_array($generations) ? $generations : [] as $generation) {
			if (is_string($generation) && !in_array($generation, $kept, true) && count($kept) < self::KeptGenerations) {
				$kept[] = $generation;
			}
		}

		$temporary = $path . '.' . getmypid();
		if (@file_put_contents($temporary, serialize($kept)) !== false) {
			@rename($temporary, $path);
		}

		return $kept;
	}

	private static function remove(string $path): void
	{
		$entries = glob($path . '/{,.}[!.]*', GLOB_BRACE);
		foreach ($entries !== false ? $entries : [] as $entry) {
			if (is_dir($entry)) {
				self::remove($entry);
			} else {
				@unlink($entry);
			}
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
