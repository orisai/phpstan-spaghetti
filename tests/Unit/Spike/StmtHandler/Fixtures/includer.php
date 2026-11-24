<?php

use PHPStan\TrinaryLogic;
use function PHPStan\Testing\assertType;
use function PHPStan\Testing\assertVariableCertainty;

function includer(): void
{
	$removed = 1;
	include __DIR__ . '/writes.php';
	assertType('float', $written);
	assertVariableCertainty(TrinaryLogic::createMaybe(), $removed);
	assertType('mixed', $removed);
	assertVariableCertainty(TrinaryLogic::createMaybe(), $neverDefined);
}
