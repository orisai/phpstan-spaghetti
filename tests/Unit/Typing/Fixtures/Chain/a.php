<?php

use PHPStan\TrinaryLogic;
use function PHPStan\Testing\assertType;
use function PHPStan\Testing\assertVariableCertainty;

$user = new stdClass();
$count = 5;
$removed = 'removed';
include __DIR__ . '/b.php';
assertType("'b'", $fromB);
assertVariableCertainty(TrinaryLogic::createYes(), $fromB);
assertType('array{1, 2}', $fromC);
assertType('5', $count);
include __DIR__ . '/declares.php';
assertType('5', $count);
assertVariableCertainty(TrinaryLogic::createYes(), $count);
assertType('mixed', $removed);
assertVariableCertainty(TrinaryLogic::createMaybe(), $removed);
assertType('42', include __DIR__ . '/c.php');
assertType('1', include __DIR__ . '/no_return.php');
