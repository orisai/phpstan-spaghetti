<?php

use function PHPStan\Testing\assertNativeType;
use function PHPStan\Testing\assertType;

$ids = [1758, 3072];
$name = 'x';
include __DIR__ . '/part.php';
assertType('int<0, max>', $count);
assertNativeType('mixed', $count);
assertType('list<int>', $ids);
assertNativeType('mixed', $ids);
assertNativeType("'x'", $name);
