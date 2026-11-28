<?php

use function PHPStan\Testing\assertType;

/**
 * @var int $count
 * @var-out int $count
 * @phpstan-var-out non-empty-string $title
 * @var-out string $title
 */
assertType('int', $count);
$title = 'Title ' . $count;
$count = $count + 1;
