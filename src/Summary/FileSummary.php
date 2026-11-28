<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Summary;

use function serialize;
use function sha1;

/**
 * @phpstan-type Variables array<string, array{string, bool}>
 * @phpstan-type Exit array<string, array{string, bool, bool}|null>
 * @phpstan-type Declared array<string, array{string, int}>
 * @phpstan-type Header array<string, array{string, int, bool}>
 * @phpstan-type Result array{exit: Exit|null, includeType: string}
 * @phpstan-type Shape array{entry: Variables, included: bool, exit: Exit|null, includeType: string, header: Header, reads: list<string>|null, contexts: array<string, Result>, outputs: Declared, invalidOutputs: list<array{string, string, int}>}
 */
final class FileSummary
{

	/** @var Variables */
	public array $entry;

	public bool $included;

	/** @var Exit|null */
	public ?array $exit;

	public string $includeType;

	/** @var Header */
	public array $header;

	/** @var list<string>|null */
	public ?array $reads;

	/** @var array<string, Result> */
	public array $contexts;

	/** @var Declared */
	public array $outputs;

	/** @var list<array{string, string, int}> */
	public array $invalidOutputs;

	/**
	 * @param Variables $entry
	 * @param Exit|null $exit
	 * @param Header $header
	 * @param list<string>|null $reads
	 * @param array<string, Result> $contexts
	 * @param Declared $outputs
	 * @param list<array{string, string, int}> $invalidOutputs
	 */
	public function __construct(
		array $entry,
		bool $included,
		?array $exit,
		string $includeType,
		array $header,
		?array $reads,
		array $contexts,
		array $outputs = [],
		array $invalidOutputs = []
	)
	{
		$this->outputs = $outputs;
		$this->invalidOutputs = $invalidOutputs;
		$this->entry = $entry;
		$this->included = $included;
		$this->exit = $exit;
		$this->includeType = $includeType;
		$this->header = $header;
		$this->reads = $reads;
		$this->contexts = $contexts;
	}

	/**
	 * @param Shape $data
	 */
	public static function fromArray(array $data): self
	{
		return new self(
			$data['entry'],
			$data['included'],
			$data['exit'],
			$data['includeType'],
			$data['header'],
			$data['reads'],
			$data['contexts'],
			$data['outputs'],
			$data['invalidOutputs'],
		);
	}

	public function entryDigest(): string
	{
		return sha1(serialize([$this->entry, $this->included]));
	}

	public function headerDigest(): string
	{
		return sha1(serialize([$this->header, $this->outputs, $this->invalidOutputs]));
	}

	public function contextDigest(string $context): string
	{
		return isset($this->contexts[$context])
			? sha1(serialize($this->contexts[$context]))
			: 'miss:' . sha1(serialize([$this->exit, $this->includeType]));
	}

	/**
	 * @return Shape
	 */
	public function toArray(): array
	{
		return [
			'entry' => $this->entry,
			'included' => $this->included,
			'exit' => $this->exit,
			'includeType' => $this->includeType,
			'header' => $this->header,
			'reads' => $this->reads,
			'contexts' => $this->contexts,
			'outputs' => $this->outputs,
			'invalidOutputs' => $this->invalidOutputs,
		];
	}

}
