<?php

use function PHPStan\Testing\assertNativeType;
use function PHPStan\Testing\assertType;

assertType('array{1758, 3072}', $ids);
assertNativeType('mixed', $ids);
assertType("'x'", $name);
assertNativeType('mixed', $name);
/** @var list<int> $ids */
assertType('list<int>', $ids);
$count = count($ids);
