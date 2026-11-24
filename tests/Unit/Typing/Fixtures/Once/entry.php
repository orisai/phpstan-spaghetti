<?php

use function PHPStan\Testing\assertType;

include_once __DIR__ . '/config.php';
assertType("'cfg'", $config);
assertType('true', include_once __DIR__ . '/config.php');
assertType('1', include_once __DIR__ . '/only.php');
if (rand(0, 1) === 1) {
	include_once __DIR__ . '/lib.php';
}

$lib = include_once __DIR__ . '/lib.php';
assertType('1|true', $lib);
assertType('true', include_once __DIR__ . '/lib.php');
include __DIR__ . '/config.php';
