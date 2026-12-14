<?php
/**
 * @orisai-spaghetti-var-out int $row
 * @orisai-spaghetti-var-out int $maybe
 * @orisai-spaghetti-var-out int $either
 */
$row = null;
include __DIR__ . '/fill.php';
$maybe = null;
include __DIR__ . '/maybe.php';
$either = 1;
include rand(0, 1) === 1 ? __DIR__ . '/fill.php' : __DIR__ . '/either.php';
