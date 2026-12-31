<?php

use PHPStan\TrinaryLogic;
use function PHPStan\Testing\assertType;
use function PHPStan\Testing\assertVariableCertainty;

$kept = 1;
include __DIR__ . '/outside/writes.php';
assertType('\'changed\'', $kept);
assertVariableCertainty(TrinaryLogic::createYes(), $written);
include __DIR__ . '/outside/contract.php';
assertVariableCertainty(TrinaryLogic::createYes(), $title);
assertType('non-empty-string', $title);
assertType('\'changed\'', $kept);
assertVariableCertainty(TrinaryLogic::createYes(), $hidden);
assertType('mixed', $hidden);
if (rand(0, 1) === 1) {
	include __DIR__ . '/outside/contract.php';
}

assertVariableCertainty(TrinaryLogic::createYes(), $title);
