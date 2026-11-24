<?php

use function PHPStan\Testing\assertType;

$value = 'before';
$value = include __DIR__ . '/assigns_and_returns.php';
assertType('5', $value);
assertType('2', $other);
if ((include __DIR__ . '/assigns_and_returns.php') === 5) {
	assertType('5', include __DIR__ . '/assigns_and_returns.php');
}

$target = 'original';
include __DIR__ . '/reference.php';
assertType("'bound'", $target);
assertType("'bound'", $bound);
$bound = 'rebound';
assertType("'bound'", $target);
