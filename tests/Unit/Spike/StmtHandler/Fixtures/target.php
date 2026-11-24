<?php

use PHPStan\TrinaryLogic;
use function PHPStan\Testing\assertType;
use function PHPStan\Testing\assertVariableCertainty;

assertType('int', $a);
assertVariableCertainty(TrinaryLogic::createYes(), $a);
assertType('mixed', $b);
assertVariableCertainty(TrinaryLogic::createMaybe(), $b);
