<?php

use function PHPStan\Testing\assertType;

assertType('SpaghettiRenderer', $this);
assertType('*ERROR*', $this->name);
assertType('int', $count);
$fromTemplate = 'from template';
