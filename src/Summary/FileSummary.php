<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Summary;

use function array_keys;
use function serialize;
use function sha1;

/**
 * @phpstan-type Variables array<string, array{string, bool}>
 * @phpstan-type Exit array<string, array{string, bool, bool}|null>
 * @phpstan-type Declared array<string, array{string, int}>
 * @phpstan-type Header array<string, array{string, int, bool}>
 * @phpstan-type Requires array<string, array{bool, string}>
 * @phpstan-type LastWrites array<string, list<array{list<string>, string|null}>>
 * @phpstan-type Result array{exit: Exit|null, includeType: string, requires: Requires, ends: list<string>, touched: list<string>}
 * @phpstan-type OpaqueRead array{file: string, byName: string|null, global: bool, outside: string|null, valid: bool}
 * @phpstan-type Shape array{entry: Variables, included: bool, exit: Exit|null, includeType: string, header: Header, reads: list<string>|null, contexts: array<string, Result>, outputs: Declared, invalidOutputs: list<array{string, string, int}>, writes: list<string>|null, certainWrites: list<string>, outputTags: array<string, array{string, int, string}>, requires: Requires, optional: list<string>, optionalTags: array<string, array{string, int, string}>, lastWrites: LastWrites, ends: list<string>, declaredWrites: list<string>, opaqueReads: array<string, OpaqueRead>, removableTags: list<string>, touched: list<string>, clobbered: array<string, int>}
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

	/** @var list<string>|null */
	public ?array $writes;

	/** @var list<string> */
	public array $certainWrites;

	/** @var array<string, array{string, int, string}> */
	public array $outputTags;

	/** @var Requires */
	public array $requires;

	/** @var list<string> */
	public array $optional;

	/** @var array<string, array{string, int, string}> */
	public array $optionalTags;

	/** @var LastWrites */
	public array $lastWrites;

	/** @var list<string> how the top level ends where it never returns (Typing\IncludeEnds) */
	public array $ends;

	/** @var list<string> what the file, or what it includes at its top level, writes only where a header declares the output */
	public array $declaredWrites;

	/**
	 * @var array<string, OpaqueRead> per header variable no known code reads, the first place that may read it: its file,
	 *     what reads by name (null for an include), whether it sees the variable as a global only and the included
	 *     file outside the analysed paths (null for an unresolved include)
	 */
	public array $opaqueReads;

	/** @var list<string> the header variables whose tags can go without a new finding here or in another file */
	public array $removableTags;

	/** @var list<string> the variables, `this` too, whose objects the top level hands to code that may change them */
	public array $touched;

	/** @var array<string, int> the variables the header says the file uses for itself, with the line of the tag */
	public array $clobbered;

	/**
	 * @param Variables $entry
	 * @param Exit|null $exit
	 * @param Header $header
	 * @param list<string>|null $reads
	 * @param array<string, Result> $contexts
	 * @param Declared $outputs
	 * @param list<array{string, string, int}> $invalidOutputs
	 * @param list<string>|null $writes
	 * @param list<string> $certainWrites
	 * @param array<string, array{string, int, string}> $outputTags
	 * @param Requires $requires
	 * @param list<string> $optional
	 * @param array<string, array{string, int, string}> $optionalTags
	 * @param LastWrites $lastWrites
	 * @param list<string> $ends
	 * @param list<string> $declaredWrites
	 * @param array<string, OpaqueRead> $opaqueReads
	 * @param list<string> $removableTags
	 * @param list<string> $touched
	 * @param array<string, int> $clobbered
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
		array $invalidOutputs = [],
		?array $writes = [],
		array $certainWrites = [],
		array $outputTags = [],
		array $requires = [],
		array $optional = [],
		array $optionalTags = [],
		array $lastWrites = [],
		array $ends = [],
		array $declaredWrites = [],
		array $opaqueReads = [],
		array $removableTags = [],
		array $touched = [],
		array $clobbered = []
	)
	{
		$this->clobbered = $clobbered;
		$this->touched = $touched;
		$this->removableTags = $removableTags;
		$this->opaqueReads = $opaqueReads;
		$this->declaredWrites = $declaredWrites;
		$this->lastWrites = $lastWrites;
		$this->ends = $ends;
		$this->optional = $optional;
		$this->optionalTags = $optionalTags;
		$this->requires = $requires;
		$this->outputTags = $outputTags;
		$this->writes = $writes;
		$this->certainWrites = $certainWrites;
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
			$data['writes'],
			$data['certainWrites'],
			$data['outputTags'],
			$data['requires'],
			$data['optional'],
			$data['optionalTags'],
			$data['lastWrites'],
			$data['ends'],
			$data['declaredWrites'],
			$data['opaqueReads'],
			$data['removableTags'],
			$data['touched'],
			$data['clobbered'],
		);
	}

	public function entryDigest(): string
	{
		return sha1(serialize([
			$this->entry,
			$this->included,
			array_keys($this->requires),
			$this->removableTags,
		]));
	}

	public function headerDigest(): string
	{
		return sha1(serialize([
			$this->header,
			$this->outputs,
			$this->invalidOutputs,
			$this->writes,
			$this->certainWrites,
			$this->outputTags,
			$this->optional,
			$this->optionalTags,
			$this->lastWrites,
			$this->declaredWrites,
			$this->opaqueReads,
			$this->clobbered,
		]));
	}

	public function contextDigest(string $context): string
	{
		return isset($this->contexts[$context])
			? sha1(serialize($this->contexts[$context]))
			: 'miss:' . sha1(serialize([
				$this->exit,
				$this->includeType,
				$this->requires,
				$this->ends,
				$this->touched,
			]));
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
			'writes' => $this->writes,
			'certainWrites' => $this->certainWrites,
			'outputTags' => $this->outputTags,
			'requires' => $this->requires,
			'optional' => $this->optional,
			'optionalTags' => $this->optionalTags,
			'lastWrites' => $this->lastWrites,
			'ends' => $this->ends,
			'declaredWrites' => $this->declaredWrites,
			'opaqueReads' => $this->opaqueReads,
			'removableTags' => $this->removableTags,
			'touched' => $this->touched,
			'clobbered' => $this->clobbered,
		];
	}

}
