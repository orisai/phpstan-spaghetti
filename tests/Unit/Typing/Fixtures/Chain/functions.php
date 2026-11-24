<?php

use PHPStan\TrinaryLogic;
use function PHPStan\Testing\assertType;
use function PHPStan\Testing\assertVariableCertainty;

function includesIntoLocalScope(): void
{
	$local = 1;
	include __DIR__ . '/local.php';
	assertType("'from local'", $fromLocal);
	assertType('1', $local);
	assertVariableCertainty(TrinaryLogic::createMaybe(), $neverDefined);
}

function terminates(bool $condition): void
{
	if ($condition) {
		$beforeEnd = 1;
		include __DIR__ . '/ends.php';
	}

	assertVariableCertainty(TrinaryLogic::createNo(), $beforeEnd);
}
