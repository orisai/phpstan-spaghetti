<?php

use function PHPStan\Testing\assertType;

$given = 5;
include __DIR__ . '/shapes.php';
assertType('int', $coalesced);
assertType("'empty'|int<min, -1>|int<1, max>", $emptied);
