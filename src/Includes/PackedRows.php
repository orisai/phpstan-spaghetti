<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Includes;

use function serialize;

/**
 * Rows by file, those of a persisted store read when asked for, as a process needs those of the files it analyses.
 *
 * @template T of array<mixed>
 */
final class PackedRows
{

	/** @var array<string, T> */
	private array $rows;

	private ?StoreFile $store;

	private string $section;

	/**
	 * @param array<string, T> $rows
	 */
	public function __construct(array $rows, ?StoreFile $store = null, string $section = '')
	{
		$this->rows = $rows;
		$this->store = $store;
		$this->section = $section;
	}

	/**
	 * @return T|null
	 */
	public function get(string $file): ?array
	{
		if (!isset($this->rows[$file]) && $this->store !== null) {
			/** @var array<string, T|null> $read */
			$read = [$file => $this->store->get($this->section, $file)];
			if ($read[$file] === null) {
				return null;
			}

			$this->rows[$file] = $read[$file];
		}

		return $this->rows[$file] ?? null;
	}

	/**
	 * @return array<string, string> the rows it was made with and those read, serialised
	 */
	public function pack(): array
	{
		$packed = [];
		foreach ($this->rows as $file => $row) {
			$packed[$file] = serialize($row);
		}

		return $packed;
	}

}
