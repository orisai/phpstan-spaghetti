<?php

use function PHPStan\Testing\assertType;

/**
 * @var int $count
 * @orisai-spaghetti-var-out int $count
 * @orisai-spaghetti-var-out non-empty-string $title
 *
 */
assertType('int', $count);
$title = 'Title ' . $count;
$count = $count + 1;
