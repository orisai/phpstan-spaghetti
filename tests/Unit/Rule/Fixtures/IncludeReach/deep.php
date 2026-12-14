<?php
/**
 * @orisai-spaghetti-var-out int $deep
 * @orisai-spaghetti-var-out int $many
 */
$deep = 1;
include __DIR__ . '/outer.php';
$many = 1;
include __DIR__ . '/many.php';
