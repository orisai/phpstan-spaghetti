<?php

use PHPStan\TrinaryLogic;
use function PHPStan\Testing\assertType;
use function PHPStan\Testing\assertVariableCertainty;

$definedTested = 'a';
$nullable = 1;
include __DIR__ . '/tests.php';
assertVariableCertainty(TrinaryLogic::createMaybe(), $isset);
assertType('mixed', $isset);
assertVariableCertainty(TrinaryLogic::createMaybe(), $empty);
assertType('mixed', $empty);
assertVariableCertainty(TrinaryLogic::createYes(), $caught);
assertType('Exception', $caught);
assertType("'a'", $definedTested);
