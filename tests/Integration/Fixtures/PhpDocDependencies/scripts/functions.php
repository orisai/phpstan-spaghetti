<?php

/** @return int the returned function */
function f_returned()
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
 * @phpstan-return positive-int the specific function
 */
function f_specific()
{
	return 1;
}

/**
 * @template R
 * @param callable(int): R $map the map of the function
 * @return R
 */
function f_mapped($map)
{
	return $map(1);
}

/**
 * @template B of int the bound of the function
 * @param class-string<B>|null $of
 * @return B
 */
function f_bound($of = null)
{
	return 1;
}

/** @param-out int $out the output of the function */
function f_output(&$out)
{
	$out = 1;
}

/** @throws void for the function */
function f_thrown()
{
	throw new RuntimeException();
}

/** @phpstan-assert int $value the assertion of the function */
function f_asserted($value)
{
	assert(is_int($value));
}

/**
 * @phpstan-pure the function
 * @return int|null
 */
function f_remembered()
{
	return rand() ? 1 : null;
}
