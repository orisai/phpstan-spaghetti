<?php

use function PHPStan\Testing\assertType;

$limit = 3;
include __DIR__ . '/init.php';
assertType('bool', $requiresLogin);
assertType('10|int<1, 5>', $limit);
assertType('string', $title);
