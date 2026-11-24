<?php
function inFunction(): void
{
	/** @var int $a */
	\PHPStan\Testing\assertType('*ERROR*', $a);
}
