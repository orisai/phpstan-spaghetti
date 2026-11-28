<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Rule\Fixtures\ParamOut;

final class ParamOut
{

	/**
	 * @param mixed $x
	 * @param-out ($flag is true ? string : int) $x
	 */
	public static function conditional(bool $flag, &$x): void
	{
		$x = $flag ? 'x' : 1;
	}

	/**
	 * @template T
	 * @param T $value
	 * @param mixed $x
	 * @param-out T $x
	 */
	public static function template($value, &$x): void
	{
		$x = $value;
	}

}
