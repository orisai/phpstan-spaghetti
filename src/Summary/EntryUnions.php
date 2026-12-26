<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Summary;

use OriPhpstan\Spaghetti\Seam\BuildWorkers;
use function array_keys;
use function arsort;
use function count;
use function preg_match;
use function preg_replace;
use function serialize;
use function sha1;

/**
 * The unions of the types the contexts of an included file give a variable, kept for the other files and later builds.
 */
final class EntryUnions
{

	/** The fewest types a union is worth a worker and keeping for. */
	private const Large = 16;

	/** What a description that no declaration of a class, function or constant can change is made of. */
	private const Constant = '~^(?:[\s{}<>()|&,\d.?-]|(?:array|list|non-empty-array|non-empty-list'
		. '|string|numeric-string|non-empty-string|non-falsy-string|int|float|bool|true|false|null|mixed|min|max)'
		. '(?![\w\\\\-]))*+$~';

	/** Quoted strings and the keys of shapes. */
	private const Literals = '~(?:\'(?:[^\'\\\\]|\\\\.)*+\'|"(?:[^"\\\\]|\\\\.)*+")(?:\??:(?!:))?|(?<=[{\s])[\w-]++\??:(?!:)~s';

	private TypeDescriptions $descriptions;

	private BuildWorkers $workers;

	/** @var array<string, string> */
	private array $known = [];

	/** @var array<string, string> */
	private array $kept = [];

	public function __construct(TypeDescriptions $descriptions, BuildWorkers $workers)
	{
		$this->descriptions = $descriptions;
		$this->workers = $workers;
	}

	/**
	 * @param array<string, string> $unions what getKept() gave
	 */
	public function start(array $unions): void
	{
		$this->known = $unions;
		$this->kept = [];
	}

	/**
	 * @return array<string, string> the unions asked for since start() that a later build may use
	 */
	public function getKept(): array
	{
		return $this->kept;
	}

	/**
	 * Unions the largest of what of() is to be asked for in forked processes.
	 *
	 * @param array<string, array<non-empty-list<string>>> $entries the types of each variable of each file
	 */
	public function prepare(array $entries): void
	{
		$sizes = [];
		$large = [];
		foreach ($entries as $variables) {
			foreach ($variables as $descriptions) {
				if (count($descriptions) < self::Large) {
					continue;
				}

				$key = self::keyOf($descriptions);
				if (!isset($this->known[$key])) {
					$sizes[$key] = count($descriptions);
					$large[$key] = $descriptions;
				}
			}
		}

		arsort($sizes);
		$this->known += $this->workers->runForked(
			array_keys($sizes),
			fn (string $key): string => $this->descriptions->union($large[$key]),
		);
	}

	/**
	 * @param non-empty-list<string> $descriptions
	 */
	public function of(array $descriptions): string
	{
		if (count($descriptions) < self::Large) {
			return $this->descriptions->union($descriptions);
		}

		$key = self::keyOf($descriptions);
		$union = $this->known[$key] ??= $this->descriptions->union($descriptions);
		if (!isset($this->kept[$key]) && self::areConstant($descriptions)) {
			$this->kept[$key] = $union;
		}

		return $union;
	}

	/**
	 * @param non-empty-list<string> $descriptions
	 */
	private static function keyOf(array $descriptions): string
	{
		return sha1(serialize($descriptions));
	}

	/**
	 * @param non-empty-list<string> $descriptions
	 */
	private static function areConstant(array $descriptions): bool
	{
		foreach ($descriptions as $description) {
			if (preg_match(self::Constant, (string) preg_replace(self::Literals, '', $description)) !== 1) {
				return false;
			}
		}

		return true;
	}

}
