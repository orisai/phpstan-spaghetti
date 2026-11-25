<?php

use function PHPStan\Testing\assertType;

$value = 'a';
include __DIR__ . '/shared.php';
assertType("'a'", $copy);
assertType("'a!'", $label);
assertType("'a!'", $inner);
for ($i = 0; $i < 3; $i++) {
	$value = 'loop';
	include __DIR__ . '/part.php';
	assertType("'loop'", $copy);
}
