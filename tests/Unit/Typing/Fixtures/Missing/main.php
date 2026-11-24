<?php

use PHPStan\TrinaryLogic;
use function PHPStan\Testing\assertType;
use function PHPStan\Testing\assertVariableCertainty;

assertType('false', include __DIR__ . '/missing.php');
assertType('mixed', include __DIR__ . '/../Chain/no_return.php');

function requiresMissing(bool $condition): void
{
	if ($condition) {
		$beforeRequire = 1;
		require __DIR__ . '/missing.php';
	}

	assertVariableCertainty(TrinaryLogic::createNo(), $beforeRequire);
}
