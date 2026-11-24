<?php
/** @var int $a */

use PHPStan\TrinaryLogic;

\PHPStan\Testing\assertType('int', $a);
\PHPStan\Testing\assertVariableCertainty(TrinaryLogic::createYes(), $a);
