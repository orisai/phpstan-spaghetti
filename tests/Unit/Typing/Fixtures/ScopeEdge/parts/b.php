<?php

use function PHPStan\Testing\assertType;

assertType('5', $count);
$from = 'b';
include __DIR__ . '/leaf.php';
