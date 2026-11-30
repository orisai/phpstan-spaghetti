<?php

use PHPStan\TrinaryLogic;
use function PHPStan\Testing\assertType;
use function PHPStan\Testing\assertVariableCertainty;

/**
 * @var-optional int $coalesced
 * @var-optional string|null $coalescedAssign
 * @var-optional int $notSet
 * @var-optional int $orAssign
 * @var-optional int $orKeyword
 * @var-optional int $andAssign
 * @var-optional int $identicalFalse
 * @var-optional int $withoutBraces
 * @var-optional int $emptied
 * @var-optional int $ternary
 * @var-optional int $elseDefault
 * @var-optional int $first
 * @var-optional int $second
 * @var-optional int $only
 * @var-optional int $other
 * @var-optional string $shortTernary
 * @var-optional int $required
 * @var-optional int $keyExists
 * @var-optional int $extracted
 * @var-optional int $given
 * @var-optional int $overwritten
 */
$coalesced = $coalesced ?? 1;
assertType('int', $coalesced);
$coalescedAssign ??= 'none';
assertType('string', $coalescedAssign);
if (!isset($notSet)) {
	$notSet = 2;
}

assertType('int', $notSet);
isset($orAssign) || $orAssign = 3;
assertType('int', $orAssign);
assertVariableCertainty(TrinaryLogic::createYes(), $orAssign);
isset($orKeyword) or $orKeyword = 'or';
assertType("'or'|int", $orKeyword);
!isset($andAssign) && $andAssign = 'and';
assertType("'and'|int", $andAssign);
assertVariableCertainty(TrinaryLogic::createYes(), $andAssign);
if (isset($identicalFalse) === false) {
	$identicalFalse = 'identical';
}

assertType("'identical'|int", $identicalFalse);
if (!isset($withoutBraces)) $withoutBraces = 'braces';
assertType("'braces'|int", $withoutBraces);
if (empty($emptied)) {
	$emptied = 'empty';
}

assertType("'empty'|int<min, -1>|int<1, max>", $emptied);
$ternary = isset($ternary) ? $ternary : 'ternary';
assertType("'ternary'|int", $ternary);
if (isset($elseDefault)) {
	echo 'given';
} else {
	$elseDefault = 'else';
}

assertType("'else'|int", $elseDefault);
if (!isset($first, $second)) {
	$first = 'first';
	$second = 'second';
}

assertType("'first'|int", $first);
assertType("'second'|int", $second);
if (!isset($only, $other)) {
	$only = 'only';
}

assertType("'only'|int", $only);
assertType('mixed', $other);
assertVariableCertainty(TrinaryLogic::createMaybe(), $other);
$shortTernary = $shortTernary ?: 'short';
assertType('non-falsy-string', $shortTernary);
isset($required) || exit;
assertType('int', $required);
if (!array_key_exists('keyExists', get_defined_vars())) {
	$keyExists = 'key';
}

assertType('mixed', $keyExists);
extract(['extracted' => 'value'] + get_defined_vars());
assertType('mixed', $extracted);
$given = $given ?? 'given';
assertType("'given'|int", $given);
$overwritten = 'plain';
assertType("'plain'", $overwritten);
