<?php

use function PHPStan\Testing\assertType;

/**
 * @var int $n
 * @var-out string $n
 */
assertType('int', $n);
$n = (string) $n;
