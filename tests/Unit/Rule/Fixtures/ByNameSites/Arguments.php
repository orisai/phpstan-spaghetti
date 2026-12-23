<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Rule\Fixtures\ByNameSites;

final class Arguments
{

	public function __construct(int $value)
	{
	}

	public function value(int $value): void
	{
	}

	public function reference(int &$value): void
	{
	}

	public static function staticValue(int $value): void
	{
	}

	public static function staticReference(int &$value): void
	{
	}

}
