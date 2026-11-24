<?php

use PHPStan\TrinaryLogic;
use function PHPStan\Testing\assertType;
use function PHPStan\Testing\assertVariableCertainty;

assertType('stdClass', $user);
assertVariableCertainty(TrinaryLogic::createYes(), $user);
assertType('5', $count);
$fromB = 'b';
unset($removed);
include __DIR__ . '/c.php';
assertType('array{1, 2}', $fromC);
