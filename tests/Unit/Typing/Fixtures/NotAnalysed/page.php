<?php

use PHPStan\TrinaryLogic;
use function PHPStan\Testing\assertType;
use function PHPStan\Testing\assertVariableCertainty;

$kept = 1;
include __DIR__ . '/outside/writes.php';
assertType('1', $kept);
assertVariableCertainty(TrinaryLogic::createMaybe(), $written);
include __DIR__ . '/outside/contract.php';
assertVariableCertainty(TrinaryLogic::createYes(), $title);
assertType('non-empty-string', $title);
assertType('1', $kept);
assertVariableCertainty(TrinaryLogic::createMaybe(), $hidden);
if (rand(0, 1) === 1) {
	include __DIR__ . '/outside/contract.php';
}

assertVariableCertainty(TrinaryLogic::createYes(), $title);
