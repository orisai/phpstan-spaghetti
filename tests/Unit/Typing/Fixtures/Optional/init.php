<?php

use PHPStan\TrinaryLogic;
use function PHPStan\Testing\assertType;
use function PHPStan\Testing\assertVariableCertainty;

/**
 * @var-optional bool $requiresLogin
 * @var-optional int<1, 5> $limit
 * @var-optional string|null $title
 * @var-optional int $kept
 */
assertVariableCertainty(TrinaryLogic::createMaybe(), $limit);
assertType('mixed', $limit);
$requiresLogin = $requiresLogin ?? false;
assertType('bool', $requiresLogin);
if (!isset($limit)) {
	$limit = 10;
}

assertVariableCertainty(TrinaryLogic::createYes(), $limit);
assertType('10|int<1, 5>', $limit);
$title ??= 'none';
assertType('string', $title);
$kept = $kept ?? 0;
$kept = 'changed';
assertType("'changed'", $kept);
