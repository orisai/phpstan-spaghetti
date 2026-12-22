<?php declare(strict_types = 1);

namespace Fixtures\Release;

final class Box
{

	/** @var list<int> */
	private array $items = [];

	public function add(int $item): void
	{
		foreach ([$item] as $value) {
			$this->items[] = $value;
		}
	}

}
