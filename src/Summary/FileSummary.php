<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Summary;

use function serialize;
use function sha1;

/**
 * @phpstan-type Variables array<string, array{string, bool}>
 * @phpstan-type Exit array<string, array{string, bool, bool}|null>
 * @phpstan-type Site array{string, int, Variables}
 * @phpstan-type Shape array{entry: Variables, exit: Exit|null, includeType: string, sites: list<Site>}
 */
final class FileSummary
{

	/** @var Variables */
	public array $entry;

	/** @var Exit|null */
	public ?array $exit;

	public string $includeType;

	/** @var list<Site> */
	public array $sites;

	/**
	 * @param Variables $entry
	 * @param Exit|null $exit
	 * @param list<Site> $sites
	 */
	public function __construct(array $entry, ?array $exit, string $includeType, array $sites)
	{
		$this->entry = $entry;
		$this->exit = $exit;
		$this->includeType = $includeType;
		$this->sites = $sites;
	}

	public static function empty(): self
	{
		return new self([], [], 'int', []);
	}

	/**
	 * @param Shape $data
	 */
	public static function fromArray(array $data): self
	{
		return new self($data['entry'], $data['exit'], $data['includeType'], $data['sites']);
	}

	public function entryDigest(): string
	{
		return sha1(serialize([$this->entry, $this->sites]));
	}

	public function exitDigest(): string
	{
		return sha1(serialize([$this->exit, $this->includeType]));
	}

	/**
	 * @return Shape
	 */
	public function toArray(): array
	{
		return [
			'entry' => $this->entry,
			'exit' => $this->exit,
			'includeType' => $this->includeType,
			'sites' => $this->sites,
		];
	}

}
