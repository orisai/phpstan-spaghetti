<?php
/**
 * @var-out int $deep
 * @var-out int $many
 */
$deep = 1;
include __DIR__ . '/outer.php';
$many = 1;
include __DIR__ . '/many.php';
