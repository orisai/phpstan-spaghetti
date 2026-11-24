<?php
/** @var int $a */


\PHPStan\Testing\assertType('int', $a);
\PHPStan\Testing\assertVariableCertainty(\PHPStan\TrinaryLogic::createYes(), $a);
\PHPStan\Testing\assertType('mixed', $undeclared);
\PHPStan\Testing\assertVariableCertainty(\PHPStan\TrinaryLogic::createMaybe(), $undeclared);
