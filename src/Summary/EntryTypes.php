<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Summary;

use PHPStan\Type\Type;

/**
 * The types the variables of a file have where it starts: those its header declares and those its include sites give.
 */
final class EntryTypes
{

	private SummaryStore $store;

	private TypeDescriptions $descriptions;

	public function __construct(SummaryStore $store, TypeDescriptions $descriptions)
	{
		$this->store = $store;
		$this->descriptions = $descriptions;
	}

	/**
	 * @return array<string, Type>
	 */
	public function of(string $file): array
	{
		$summary = $this->store->get($file);
		$types = [];
		foreach ($summary !== null ? $summary->header + $summary->entry : [] as $name => [$description]) {
			$types[$name] = $this->descriptions->resolve($description);
		}

		return $types;
	}

}
