<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Includes;

use function array_keys;
use function fclose;
use function fopen;
use function fread;
use function fseek;
use function fstat;
use function is_array;
use function pack;
use function serialize;
use function strlen;
use function substr;
use function unpack;
use function unserialize;

/**
 * A persisted store of a head every process needs and of rows read one at a time, by section and key.
 */
final class StoreFile
{

	/** The bytes of the length of the head and of the whole file. */
	private const Lengths = 16;

	private const RowLength = 8;

	/** @var array<string, mixed> */
	private array $head;

	/** @var array<string, array<string, int>> by section and key, where the row starts after the head */
	private array $offsets;

	private int $rows;

	private string $contents;

	/** @var resource|null */
	private $file;

	/**
	 * @param array<string, mixed> $head
	 * @param array<string, array<string, int>> $offsets
	 * @param resource|null $file null: read from the contents
	 */
	private function __construct(array $head, array $offsets, int $rows, string $contents, $file)
	{
		$this->head = $head;
		$this->offsets = $offsets;
		$this->rows = $rows;
		$this->contents = $contents;
		$this->file = $file;
	}

	/**
	 * Keeps the contents, which processes forked later share.
	 */
	public static function ofContents(string $contents): ?self
	{
		$length = self::headLength(substr($contents, 0, self::Lengths), strlen($contents));

		return $length !== null
			? self::ofHead(substr($contents, self::Lengths, $length), $length, $contents, null)
			: null;
	}

	/**
	 * Keeps the file open and reads each row when asked for, in a process that forks none.
	 */
	public static function ofPath(string $path): ?self
	{
		$file = @fopen($path, 'r');
		if ($file === false) {
			return null;
		}

		$length = self::headLength((string) fread($file, self::Lengths), fstat($file)['size'] ?? 0);
		$store = $length !== null ? self::ofHead(self::read($file, $length), $length, '', $file) : null;
		if ($store === null) {
			fclose($file);
		}

		return $store;
	}

	/**
	 * @param array<string, mixed> $head
	 * @param array<string, array<string, string>> $sections the serialised rows of each section by their keys
	 */
	public static function pack(array $head, array $sections): string
	{
		$offsets = [];
		$rows = '';
		foreach ($sections as $section => $packed) {
			$offsets[$section] = [];
			foreach ($packed as $key => $row) {
				$offsets[$section][$key] = strlen($rows);
				$rows .= pack('J', strlen($row)) . $row;
			}
		}

		$packedHead = serialize([$head, $offsets]);
		$length = strlen($packedHead);

		return pack('JJ', $length, self::Lengths + $length + strlen($rows)) . $packedHead . $rows;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function getHead(): array
	{
		return $this->head;
	}

	/**
	 * @return list<string>
	 */
	public function getKeys(string $section): array
	{
		return array_keys($this->offsets[$section] ?? []);
	}

	/**
	 * @return array<mixed>|null
	 */
	public function get(string $section, string $key): ?array
	{
		$offset = $this->offsets[$section][$key] ?? null;
		if ($offset === null) {
			return null;
		}

		$offset += $this->rows;
		if ($this->file === null) {
			$row = substr(
				$this->contents,
				$offset + self::RowLength,
				self::length(substr($this->contents, $offset, self::RowLength)),
			);
		} else {
			fseek($this->file, $offset);
			$row = self::read($this->file, self::length(self::read($this->file, self::RowLength)));
		}

		$unpacked = @unserialize($row, ['allowed_classes' => false]);

		return is_array($unpacked) ? $unpacked : null;
	}

	private static function headLength(string $lengths, int $size): ?int
	{
		if (strlen($lengths) !== self::Lengths || self::length(substr($lengths, self::RowLength)) !== $size) {
			return null;
		}

		return self::length($lengths);
	}

	/**
	 * @param resource|null $file
	 */
	private static function ofHead(string $packed, int $length, string $contents, $file): ?self
	{
		$data = @unserialize($packed, ['allowed_classes' => false]);
		if (!is_array($data)) {
			return null;
		}

		/** @var array{array<string, mixed>, array<string, array<string, int>>} $data */
		return new self($data[0], $data[1], self::Lengths + $length, $contents, $file);
	}

	private static function length(string $packed): int
	{
		/** @var array{1: int}|false $length */
		$length = @unpack('J', $packed);

		return $length !== false ? $length[1] : 0;
	}

	/**
	 * @param resource $file
	 */
	private static function read($file, int $length): string
	{
		$read = '';
		while (($left = $length - strlen($read)) > 0) {
			$part = fread($file, $left);
			if ($part === false || $part === '') {
				break;
			}

			$read .= $part;
		}

		return $read;
	}

}
