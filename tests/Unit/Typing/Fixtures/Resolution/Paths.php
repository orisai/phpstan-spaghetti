<?php

namespace Spaghetti\Resolution;

final class Paths
{

	public const Parts = __DIR__ . '/parts';

	public const Nested = self::Parts . '/nested';

	public function render(string $title): void
	{
		include self::Parts . '/e.php';
	}

}
