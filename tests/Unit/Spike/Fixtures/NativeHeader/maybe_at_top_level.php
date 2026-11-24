<?php


if (rand(0, 1) === 1) {
	$a = 'x';
}

\PHPStan\Testing\assertType('mixed', $a);
\PHPStan\Testing\assertVariableCertainty(\PHPStan\TrinaryLogic::createMaybe(), $a);

function maybeInFunction(): void
{
	if (rand(0, 1) === 1) {
		$a = 'x';
	}

	\PHPStan\Testing\assertType("'x'", $a);
	\PHPStan\Testing\assertVariableCertainty(\PHPStan\TrinaryLogic::createMaybe(), $a);
}
