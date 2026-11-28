<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Rule\Fixtures\Overwrites;

use function rand;

final class PromisingFiller
{

	/**
	 * @param array<int> $into
	 * @param-out array<int> $into
	 */
	public function __construct(array &$into = [])
	{
		$into[] = 1;
	}

	/**
	 * @param array<int> $into
	 * @param-out array<int> $into
	 */
	public function fill(array &$into): void
	{
		$into[] = 1;
	}

	/**
	 * @param array<int> $into
	 * @param-out array<int> $into
	 */
	public static function fillStatic(array &$into): void
	{
		$into[] = 1;
	}

	/**
	 * @param array<int> $into
	 */
	public static function maybeFill(array &$into): void
	{
		if (rand(0, 1) === 1) {
			$into[] = 1;
		}
	}

}
