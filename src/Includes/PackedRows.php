<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Includes;

use function serialize;
use function unserialize;

/**
 * Rows of a store by file, each kept serialised until asked for, as a process needs those of the files it analyses.
 *
 * @template T of array<mixed>
 */
final class PackedRows
{

	/** @var array<string, T> */
	private array $rows;

	/** @var array<string, string> */
	private array $packed;

	/**
	 * @param array<string, T> $rows
	 * @param array<string, string> $packed
	 */
	public function __construct(array $rows, array $packed = [])
	{
		$this->rows = $rows;
		$this->packed = $packed;
	}

	/**
	 * @return T|null
	 */
	public function get(string $file): ?array
	{
		if (isset($this->packed[$file])) {
			/** @var array<string, T> $unpacked */
			$unpacked = [$file => unserialize($this->packed[$file], ['allowed_classes' => false])];
			$this->rows += $unpacked;
			unset($this->packed[$file]);
		}

		return $this->rows[$file] ?? null;
	}

	/**
	 * @return array<string, string>
	 */
	public function pack(): array
	{
		foreach ($this->rows as $file => $row) {
			$this->packed[$file] = serialize($row);
		}

		$this->rows = [];

		return $this->packed;
	}

}
