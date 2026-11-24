<?php
/**
 * @var int $count
 * @var string $title
 * @var int $wide
 * @var string $maybe
 * @var string $onlyHeader
 */

use PHPStan\TrinaryLogic;
use function PHPStan\Testing\assertType;
use function PHPStan\Testing\assertVariableCertainty;

assertType('5|7', $count);
assertType("'x'|'y'", $title);
assertType('int', $wide);
assertType("'m'", $maybe);
assertVariableCertainty(TrinaryLogic::createYes(), $maybe);
assertType('string', $onlyHeader);
