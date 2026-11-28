<?php

use PHPStan\TrinaryLogic;
use function PHPStan\Testing\assertType;
use function PHPStan\Testing\assertVariableCertainty;

function includeIn(): void
{
	$definedTested = 'a';
	if (rand(0, 1) === 1) {
		$maybeTested = 1;
	}

	$nullable = rand(0, 1) === 1 ? 1 : null;
	include __DIR__ . '/tests.php';
	assertVariableCertainty(TrinaryLogic::createMaybe(), $neverMentioned);
	assertType('mixed', $neverMentioned);
	assertVariableCertainty(TrinaryLogic::createMaybe(), $isset);
	assertType('mixed', $isset);
	assertVariableCertainty(TrinaryLogic::createMaybe(), $empty);
	assertVariableCertainty(TrinaryLogic::createMaybe(), $coalesce);
	assertVariableCertainty(TrinaryLogic::createMaybe(), $issetOffset);
	assertVariableCertainty(TrinaryLogic::createMaybe(), $compacted);
	assertVariableCertainty(TrinaryLogic::createYes(), $byReference);
	assertVariableCertainty(TrinaryLogic::createYes(), $global);
	assertType('mixed', $global);
	assertVariableCertainty(TrinaryLogic::createYes(), $appended);
	assertType('mixed', $appended);
	assertVariableCertainty(TrinaryLogic::createYes(), $offset);
	assertType('mixed', $offset);
	assertVariableCertainty(TrinaryLogic::createYes(), $listed);
	assertVariableCertainty(TrinaryLogic::createYes(), $foreachValue);
	assertType('1', $foreachValue);
	assertVariableCertainty(TrinaryLogic::createYes(), $caught);
	assertType('Exception', $caught);
	assertVariableCertainty(TrinaryLogic::createYes(), $static);
	assertVariableCertainty(TrinaryLogic::createMaybe(), $unset);
	assertVariableCertainty(TrinaryLogic::createYes(), $definedTested);
	assertType("'a'", $definedTested);
	assertVariableCertainty(TrinaryLogic::createMaybe(), $maybeTested);
	assertType('mixed', $maybeTested);
	assertType('1', $nullable);
	assertVariableCertainty(TrinaryLogic::createMaybe(), $nestedTested);
	assertVariableCertainty(TrinaryLogic::createYes(), $nestedWritten);
	assertType('1', $nestedWritten);
}
