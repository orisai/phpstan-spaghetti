<?php

use PHPStan\TrinaryLogic;
use function PHPStan\Testing\assertType;
use function PHPStan\Testing\assertVariableCertainty;

$refilled = ['before'];
$given = 'given';
$conditional = 'conditional';
$_GET = ['a' => 1, 'b' => 2, 'kept' => 3];
include __DIR__ . '/unsets.php';
assertType('mixed', $refilled);
assertVariableCertainty(TrinaryLogic::createYes(), $refilled);
assertVariableCertainty(TrinaryLogic::createMaybe(), $handle);
assertVariableCertainty(TrinaryLogic::createMaybe(), $given);
assertType('mixed', $given);
assertVariableCertainty(TrinaryLogic::createMaybe(), $conditional);
assertType('array<mixed>', $_GET);

function includeIn(bool $first): void
{
	$given = 'given';
	$dropped = 'dropped';
	if ($first) {
		include_once __DIR__ . '/drops.php';
	}

	include __DIR__ . '/unsets.php';
	assertVariableCertainty(TrinaryLogic::createMaybe(), $given);
	include_once __DIR__ . '/drops.php';
	assertVariableCertainty(TrinaryLogic::createMaybe(), $dropped);
}
