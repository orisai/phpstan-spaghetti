<?php
/**
 * @var int $viaPart
 * @var int $hidden
 * @var int $written
 * @var int $global
 * @var int $unset
 * @phpstan-var int $absent
 */
include __DIR__ . '/part.php';
$written = 1;
unset($unset);

function load(): void
{
	global $global;
	include __DIR__ . '/hidden.php';
}
