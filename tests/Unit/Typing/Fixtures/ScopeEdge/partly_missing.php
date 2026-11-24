<?php

use PHPStan\TrinaryLogic;
use function PHPStan\Testing\assertType;
use function PHPStan\Testing\assertVariableCertainty;

function spaghettiPartlyMissingInclude(): void
{
	$count = 5;
	$which = rand(0, 1) === 1 ? 'a' : 'gone';
	$value = include __DIR__ . "/parts/$which.php";
	assertType('1|false', $value);
	assertVariableCertainty(TrinaryLogic::createMaybe(), $from);
}

function spaghettiPartlyMissingRequire(): void
{
	$count = 5;
	$which = rand(0, 1) === 1 ? 'a' : 'gone';
	$value = require __DIR__ . "/parts/$which.php";
	assertType('1', $value);
	assertType("'a'", $from);
	assertType('6', $leaf);
}
