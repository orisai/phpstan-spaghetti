<?php

use PHPStan\TrinaryLogic;
use function PHPStan\Testing\assertType;
use function PHPStan\Testing\assertVariableCertainty;

assertType('int', $count);
assertVariableCertainty(TrinaryLogic::createMaybe(), $count);
assertType('stdClass|null', $user);
if ($user !== null) {
	assertType('mixed~null', $user);
}

if (isset($count)) {
	assertType('mixed~null', $count);
}

assertType('mixed~null', $count ?? 'default');
