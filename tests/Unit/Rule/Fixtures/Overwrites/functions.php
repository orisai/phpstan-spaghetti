<?php declare(strict_types = 1);

/**
 * @param array<int> $into
 */
function spaghettiMaybeFill(array &$into): void
{
	if (rand(0, 1) === 1) {
		$into[] = 1;
	}
}

/**
 * @param array<int> $into
 * @param-out array<int> $into
 */
function spaghettiFill(array &$into): void
{
	$into[] = 1;
}
