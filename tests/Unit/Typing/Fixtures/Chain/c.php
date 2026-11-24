<?php

use PHPStan\TrinaryLogic;
use function PHPStan\Testing\assertType;
use function PHPStan\Testing\assertVariableCertainty;

assertType("5|'x'", $count);
assertVariableCertainty(TrinaryLogic::createYes(), $count);
assertType('mixed', $fromB);
assertVariableCertainty(TrinaryLogic::createMaybe(), $fromB);
$fromC = [1, 2];

return 42;
