<?php
/**
 * @var int $count
 * @var-out int $count
 * @phpstan-var-out non-empty-string $title
 * @var-out string $title
 */
$title = 'Title ' . $count;
$count = $count + 1;
$leaked = true;
