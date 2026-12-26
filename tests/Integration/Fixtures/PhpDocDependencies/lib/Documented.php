<?php

/**
 * @template T of int
 * @property int $magic
 * @method int made()
 * @phpstan-type Row array{id: int}
 */
class Documented
{

	/** @var int the constant */
	public const LIMIT = 10;

	/** @var int the property */
	public $count = 0;

	/** @phpstan-var int the specific property */
	public $specificCount = 0;

	/** @var T */
	public $generic;

	/** @var Row */
	public $row;

	public function __get(string $name)
	{
		return 1;
	}

	/** @return int the returned method */
	public function returned()
	{
		/** @var int $inline */
		$inline = anything();
		/** @phpstan-var int $specific */
		$specific = anything();
		assert(is_int($specific));
		return $inline; // @phpstan-ignore return.type
	}

	/**
	 * @return int
	 * @phpstan-return positive-int the specific method
	 */
	public function specific()
	{
		return 1;
	}

	/**
	 * @template R
	 * @param callable(int): R $map the map of the method
	 * @return R
	 */
	public function mapped($map)
	{
		return $map(1);
	}

	/**
	 * @template B of int the bound of the method
	 * @param class-string<B>|null $of
	 * @return B
	 */
	public function bound($of = null)
	{
		return 1;
	}

	/** @param-out int $out the output of the method */
	public function output(&$out)
	{
		$out = 1;
	}

	/** @throws void for the method */
	public function thrown()
	{
		throw new RuntimeException();
	}

	/** @phpstan-assert int $value the assertion of the method */
	public function asserted($value)
	{
		assert(is_int($value));
	}

	/**
	 * @phpstan-pure the method
	 * @return int|null
	 */
	public function remembered()
	{
		return rand() ? 1 : null;
	}

}
