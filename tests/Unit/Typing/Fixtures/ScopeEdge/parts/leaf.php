<?php

use function PHPStan\Testing\assertType;

assertType('5', $count);
$leaf = $count + 1;
