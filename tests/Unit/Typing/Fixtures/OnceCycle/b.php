<?php

use PHPStan\TrinaryLogic;
use function PHPStan\Testing\assertType;
use function PHPStan\Testing\assertVariableCertainty;

assertType("'a'", $fromA);
assertVariableCertainty(TrinaryLogic::createYes(), $fromA);
$fromB = 'b';
assertType('true', include_once __DIR__ . '/a.php');
assertType('true', include_once __FILE__);
