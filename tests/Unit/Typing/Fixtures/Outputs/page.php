<?php

use PHPStan\TrinaryLogic;
use function PHPStan\Testing\assertType;
use function PHPStan\Testing\assertVariableCertainty;

$count = 1;
include __DIR__ . '/out.php';
assertType('non-empty-string', $title);
assertType('int', $count);
if (rand(0, 1) === 1) {
	include __DIR__ . '/cond.php';
}

assertVariableCertainty(TrinaryLogic::createMaybe(), $flag);
$n = 3;
include __DIR__ . '/inout.php';
assertType('string', $n);
