<?php

use PHPStan\TrinaryLogic;
use function PHPStan\Testing\assertType;
use function PHPStan\Testing\assertVariableCertainty;

include_once rand(0, 1) === 1 ? __DIR__ . '/parts/once_a.php' : __DIR__ . '/parts/once_b.php';
assertVariableCertainty(TrinaryLogic::createMaybe(), $fromOnceA);
assertVariableCertainty(TrinaryLogic::createMaybe(), $fromOnceB);
$again = include_once __DIR__ . '/parts/once_a.php';
assertType('1|true', $again);
assertVariableCertainty(TrinaryLogic::createMaybe(), $fromOnceA);
