<?php

use PHPStan\TrinaryLogic;
use function PHPStan\Testing\assertType;
use function PHPStan\Testing\assertVariableCertainty;

function spaghettiConditionalTernary(): void
{
	$count = 1;
	include rand(0, 1) === 1 ? __DIR__ . '/parts/a.php' : __DIR__ . '/parts/b.php';
	assertType("'a'|'b'", $from);
	assertType('1', $seen);
	assertVariableCertainty(TrinaryLogic::createMaybe(), $onlyA);
}

function spaghettiConditionalConcatenatedTernary(): void
{
	$count = 2;
	include __DIR__ . (rand(0, 1) === 1 ? '/parts/a.php' : '/parts/b.php');
	assertType("'a'|'b'", $from);
	assertType('2', $seen);
}

function spaghettiConditionalShortTernary(): void
{
	$count = 3;
	include __DIR__ . '/' . ('' ?: 'parts/b.php');
	assertType("'b'", $from);
}

function spaghettiConditionalKnownCondition(): void
{
	$count = 4;
	$always = true;
	include $always ? __DIR__ . '/parts/a.php' : __DIR__ . '/parts/b.php';
	assertType("'a'", $from);
	assertVariableCertainty(TrinaryLogic::createYes(), $onlyA);
}
