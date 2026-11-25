<?php

use function PHPStan\Testing\assertType;

$value = 'a';
include __DIR__ . '/part.php';
assertType("'a'", $copy);
