<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Summary;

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
use function unserialize;

/**
 * @phpstan-type Walk array{exit: Exit|null, includeType: string, sites: array<string, list<Site>>, consumed: list<string>}
 * @phpstan-type Entry array{key: string, consumed: array<string, string|null>, walk: Walk}
 * @phpstan-import-type Variables from FileSummary
 * @phpstan-import-type Exit from FileSummary
 * @phpstan-import-type Site from FileSummary
 */
final class WalkCache
{

	private string $directory;

	/** @var array<string, Entry> */
	private array $pending = [];

	public function __construct(string $directory)
	{
		$this->directory = $directory;
	}

	/**
	 * @return Entry|null
	 */
	public function get(string $file, string $key): ?array
	{
		$entry = $this->pending[$file] ?? null;
		if ($entry === null) {
			$path = $this->path($file);
			$contents = is_file($path) ? @file_get_contents($path) : false;
			$data = $contents !== false ? @unserialize($contents, ['allowed_classes' => false]) : null;
			/** @var array{key: string, consumed: array<string, string|null>, walk: Walk}|null $entry */
			$entry = is_array($data) ? $data : null;
		}

		return $entry !== null && $entry['key'] === $key ? $entry : null;
	}

	/**
	 * @param array<string, string|null> $consumed
	 * @param Walk $walk
	 */
	public function put(string $file, string $key, array $consumed, array $walk): void
	{
		$this->pending[$file] = ['key' => $key, 'consumed' => $consumed, 'walk' => $walk];
	}

	public function flush(): void
	{
		if (!is_dir($this->directory)) {
			@mkdir($this->directory, 0777, true);
		}

		foreach ($this->pending as $file => $entry) {
			$path = $this->path($file);
			$temporary = $path . '.' . getmypid();
			if (@file_put_contents($temporary, serialize($entry)) !== false) {
				@rename($temporary, $path);
			}
		}

		$this->pending = [];
	}

	private function path(string $file): string
	{
		return $this->directory . '/' . sha1($file) . '.ser';
	}

}
