<?php

use Tests\OriPhpstan\Spaghetti\Unit\Rule\Fixtures\ParamOut\ParamOut;
use function PHPStan\Testing\assertType;

/** @var string $s */
ParamOut::conditional(true, $s);
assertType('string', $s);
ParamOut::conditional(false, $s);
assertType('int', $s);
ParamOut::template('x', $s);
assertType('\'x\'', $s);
ParamOut::template(5, $s);
assertType('5', $s);
