<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Summary;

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

	/** The fewest types a union is worth keeping for. */
	private const KeptFrom = 16;

	/** What a description that no declaration of a class, function or constant can change is made of. */
	private const Constant = '~^(?:[\s{}<>()|&,\d.?-]|(?:array|list|non-empty-array|non-empty-list'
		. '|string|numeric-string|non-empty-string|non-falsy-string|int|float|bool|true|false|null|mixed|min|max)'
		. '(?![\w\\\\-]))*+$~';

	/** Quoted strings and the keys of shapes. */
	private const Literals = '~(?:\'(?:[^\'\\\\]|\\\\.)*+\'|"(?:[^"\\\\]|\\\\.)*+")(?:\??:(?!:))?|(?<=[{\s])[\w-]++\??:(?!:)~s';

	private TypeDescriptions $descriptions;

	/** @var array<string, string> */
	private array $known = [];

	/** @var array<string, string> */
	private array $kept = [];

	public function __construct(TypeDescriptions $descriptions)
	{
		$this->descriptions = $descriptions;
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
	 * @param non-empty-list<string> $descriptions
	 */
	public function of(array $descriptions): string
	{
		if (count($descriptions) < self::KeptFrom) {
			return $this->descriptions->union($descriptions);
		}

		$key = sha1(serialize($descriptions));
		$union = $this->known[$key] ??= $this->descriptions->union($descriptions);
		if (!isset($this->kept[$key]) && self::areConstant($descriptions)) {
			$this->kept[$key] = $union;
		}

		return $union;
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
