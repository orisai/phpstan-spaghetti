<?php

use function PHPStan\Testing\assertType;

$count = 5;
$which = rand(0, 1) === 1 ? 'a' : 'b';
include __DIR__ . "/parts/$which.php";
assertType("'a'|'b'", $from);
assertType('6', $leaf);
