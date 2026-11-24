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

assertType('int', $count);
assertType('string', $title);
assertType('int', $wide);
assertType('string', $maybe);
assertVariableCertainty(TrinaryLogic::createYes(), $maybe);
assertType('string', $onlyHeader);
