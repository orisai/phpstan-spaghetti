<?php

use PHPStan\TrinaryLogic;
use function PHPStan\Testing\assertVariableCertainty;

assertVariableCertainty(TrinaryLogic::createMaybe(), $z);
