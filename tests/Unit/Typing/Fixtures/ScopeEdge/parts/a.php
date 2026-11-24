<?php

use function PHPStan\Testing\assertType;

assertType('5', $count);
$from = 'a';
include __DIR__ . '/leaf.php';
