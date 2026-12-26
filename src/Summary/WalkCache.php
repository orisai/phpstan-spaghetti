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
use function strpos;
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
 * The walks of earlier builds and of the other workers of this one: a file per walked file and walk key, in a directory
 * per walk salt (a generation), each key locked while it is looked up and walked.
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

	private const RecentGenerations = 8;

	private const RecentLifetime = 3_600;

	private const FileMarker = 'file';

	private const Unions = 'unions.ser';

	private const BuiltMarker = 'built';

	private const TemporaryLifetime = 3_600;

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
		if (!is_dir($root)) {
			@mkdir($root, 0777, true);
		}

		$built = sprintf('%.6F', microtime(true));
		if (!self::create($this->directory, self::BuiltMarker, $built)) {
			self::write($this->directory . '/' . self::BuiltMarker, $built);
		}
	}

	/**
	 * @return resource|null
	 */
	public function lock(string $file, string $key)
	{
		$directory = $this->directoryOf($file);
		if (!is_file($directory . '/' . self::FileMarker) && !self::create($directory, self::FileMarker, $file)) {
			// Created by another process meanwhile, or by one killed before it named the file.
			self::write($directory . '/' . self::FileMarker, $file); // @codeCoverageIgnore a race with another process
		}

		$handle = @fopen($directory . '/' . $key . '.lock', 'c');
		if ($handle === false) {
			return null; // @codeCoverageIgnore IO: the lock file cannot be opened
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
			return; // @codeCoverageIgnore only after lock() could not open the lock file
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
	 * @return array<string, string>
	 */
	public function getUnions(): array
	{
		$path = $this->directory . '/' . self::Unions;
		$contents = is_file($path) ? @file_get_contents($path) : false;
		$data = $contents !== false ? @unserialize($contents, ['allowed_classes' => false]) : null;
		/** @var array<string, string> $unions */
		$unions = is_array($data) ? $data : [];

		return $unions;
	}

	/**
	 * @param array<string, string> $unions
	 */
	public function putUnions(array $unions): void
	{
		self::write($this->directory . '/' . self::Unions, serialize($unions));
	}

	/**
	 * Deletes the generations no build uses any more (keptGenerations()), the walks of files that no longer exist, the
	 * oldest walks no build used lately, the locks and the temporaries of processes that died writing one.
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
			if (self::isTemporary($directory)) {
				self::removeAbandoned($directory); // @codeCoverageIgnore a temporary directory another build left

				continue; // @codeCoverageIgnore a temporary directory another build left
			}

			$file = @file_get_contents($directory . '/' . self::FileMarker);
			if ($file === false || $file === '' || !is_file($file)) {
				self::remove($directory);

				continue;
			}

			$locks = glob($directory . '/*.lock');
			foreach ($locks !== false ? $locks : [] as $lock) {
				@unlink($lock);
			}

			$temporaries = glob($directory . '/*.{ser,' . self::FileMarker . '}.*', GLOB_BRACE);
			foreach ($temporaries !== false ? $temporaries : [] as $temporary) {
				self::removeAbandoned($temporary);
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
	 * The generations of the last walk salts and of those built within the last hour, at most a few more, this build's
	 * first, by the time of their last build; deletes the others and whatever else the directory holds.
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

			if (self::isTemporary($entry)) {
				self::removeAbandoned($entry); // @codeCoverageIgnore a temporary directory another build left

				continue; // @codeCoverageIgnore a temporary directory another build left
			}

			$time = strlen($name) === 16 ? @file_get_contents($entry . '/' . self::BuiltMarker) : false;
			if ($time === false || !is_numeric($time)) {
				self::remove($entry);

				continue;
			}

			$built[] = [(float) $time, $name];
		}

		rsort($built);
		$kept = [$this->generation];
		foreach ($built as [$time, $generation]) {
			if (
				count($kept) < self::KeptGenerations
				|| ($time >= $this->started - self::RecentLifetime && count($kept) < self::RecentGenerations)
			) {
				$kept[] = $generation;
			} else {
				self::remove($this->root . '/' . $generation);
			}
		}

		$temporaries = glob($this->directory . '/{' . self::BuiltMarker . ',' . self::Unions . '}.*', GLOB_BRACE);
		foreach ($temporaries !== false ? $temporaries : [] as $temporary) {
			self::removeAbandoned($temporary); // @codeCoverageIgnore a temporary another build left
		}

		return $kept;
	}

	/**
	 * Creates the directory with its name file whole: a directory renamed into place, never seen without the file.
	 */
	private static function create(string $directory, string $marker, string $contents): bool
	{
		if (is_dir($directory)) {
			return false;
		}

		$temporary = $directory . '.' . getmypid() . '.' . uniqid();
		if (
			!@mkdir($temporary)
			|| @file_put_contents($temporary . '/' . $marker, $contents) === false
			|| !@rename($temporary, $directory)
		) {
			self::remove($temporary); // @codeCoverageIgnore another build renamed its directory into place first

			return false; // @codeCoverageIgnore another build renamed its directory into place first
		}

		return true;
	}

	private static function write(string $path, string $contents): void
	{
		$temporary = $path . '.' . getmypid() . '.' . uniqid();
		if (@file_put_contents($temporary, $contents) === false || !@rename($temporary, $path)) {
			@unlink($temporary); // @codeCoverageIgnore IO or a race: writing or renaming the file failed
		}
	}

	private static function isTemporary(string $path): bool
	{
		return strpos(basename($path), '.') !== false;
	}

	private static function removeAbandoned(string $path): void
	{
		if ((int) @filemtime($path) < time() - self::TemporaryLifetime) {
			self::remove($path);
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
