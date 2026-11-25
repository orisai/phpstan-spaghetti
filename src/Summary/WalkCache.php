<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Summary;

use function array_values;
use function count;
use function file_get_contents;
use function file_put_contents;
use function getmypid;
use function is_array;
use function is_dir;
use function is_file;
use function mkdir;
use function rename;
use function serialize;
use function sha1;
use function unlink;
use function unserialize;

/**
 * @phpstan-type Walk array{exit: Exit|null, includeType: string, sites: array<string, list<Site>>, header: Header, consumed: list<string>, resolved: array<int, list<string>>}
 * @phpstan-type Entry array{key: string, consumed: array<string, string|null>, walk: Walk}
 * @phpstan-import-type Variables from FileSummary
 * @phpstan-import-type Exit from FileSummary
 * @phpstan-import-type Site from FileSummary
 * @phpstan-import-type Header from FileSummary
 */
final class WalkCache
{

	private const EntriesPerFile = 8;

	private string $directory;

	/** @var array<string, list<Entry>> */
	private array $loaded = [];

	/** @var array<string, Entry> */
	private array $pending = [];

	public function __construct(string $directory)
	{
		$this->directory = $directory;
	}

	/**
	 * @return list<Entry> the walks of the file under the key, the latest first
	 */
	public function get(string $file, string $key): array
	{
		$entries = [];
		if (($this->pending[$file]['key'] ?? null) === $key) {
			$entries[] = $this->pending[$file];
		}

		foreach ($this->load($file) as $entry) {
			if ($entry['key'] === $key) {
				$entries[] = $entry;
			}
		}

		return $entries;
	}

	/**
	 * @param array<string, string|null> $consumed
	 * @param Walk $walk
	 */
	public function put(string $file, string $key, array $consumed, array $walk): void
	{
		if (isset($this->pending[$file])) {
			$this->keep($file, $this->pending[$file]);
		}

		$this->pending[$file] = ['key' => $key, 'consumed' => $consumed, 'walk' => $walk];
	}

	public function flush(): void
	{
		if (!is_dir($this->directory)) {
			@mkdir($this->directory, 0777, true);
		}

		$indexPath = $this->directory . '/index';
		$contents = is_file($indexPath) ? @file_get_contents($indexPath) : false;
		$index = $contents !== false ? @unserialize($contents, ['allowed_classes' => false]) : [];
		/** @var array<string, string> $index */
		$index = is_array($index) ? $index : [];
		foreach ($this->pending as $file => $entry) {
			$this->keep($file, $entry);
			$path = $this->path($file);
			$index[$path] = $file;
			self::write($path, $this->loaded[$file]);
		}

		// The walks of deleted files.
		foreach ($index as $path => $file) {
			if (!is_file($file)) {
				@unlink($path);
				unset($index[$path]);
			}
		}

		self::write($indexPath, $index);
		$this->pending = [];
		$this->loaded = [];
	}

	/**
	 * @param array<mixed> $data
	 */
	private static function write(string $path, array $data): void
	{
		$temporary = $path . '.' . getmypid();
		if (@file_put_contents($temporary, serialize($data)) !== false) {
			@rename($temporary, $path);
		}
	}

	/**
	 * @param Entry $entry
	 */
	private function keep(string $file, array $entry): void
	{
		$entries = [$entry];
		foreach ($this->load($file) as $other) {
			if (
				($other['key'] !== $entry['key'] || $other['consumed'] !== $entry['consumed'])
				&& count($entries) < self::EntriesPerFile
			) {
				$entries[] = $other;
			}
		}

		$this->loaded[$file] = $entries;
	}

	/**
	 * @return list<Entry>
	 */
	private function load(string $file): array
	{
		if (isset($this->loaded[$file])) {
			return $this->loaded[$file];
		}

		$path = $this->path($file);
		$contents = is_file($path) ? @file_get_contents($path) : false;
		$data = $contents !== false ? @unserialize($contents, ['allowed_classes' => false]) : null;
		/** @var list<Entry> $entries */
		$entries = is_array($data) && array_values($data) === $data ? $data : [];

		return $this->loaded[$file] = $entries;
	}

	private function path(string $file): string
	{
		return $this->directory . '/' . sha1($file) . '.ser';
	}

}
