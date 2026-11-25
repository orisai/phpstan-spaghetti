<?php

use function PHPStan\Testing\assertType;

$value = 2;
include __DIR__ . '/shared.php';
assertType('2', $copy);
assertType("'2!'", $label);
assertType("'2!'", $inner);
