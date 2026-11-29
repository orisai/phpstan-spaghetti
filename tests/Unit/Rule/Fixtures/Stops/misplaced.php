<?php
/** @var int $plain */
$plain = 1;
/** @var-out int $later */
$later = 1;

function misplaced(): void
{
	/** @phpstan-var-out int $inner */
	$inner = 1;
	/** @var-optional int $optional */
	$optional = 2;
}
