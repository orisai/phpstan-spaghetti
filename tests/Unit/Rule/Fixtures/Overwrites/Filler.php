<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Rule\Fixtures\Overwrites;

final class Filler
{

	/**
	 * @param array<int> $into
	 */
	public function __construct(array &$into = [])
	{
		$into[] = 1;
	}

	/**
	 * @param array<int> $into
	 */
	public function fill(array &$into): void
	{
		$into[] = 1;
	}

	/**
	 * @param array<int> $into
	 */
	public static function fillStatic(array &$into): void
	{
		$into[] = 1;
	}

}
