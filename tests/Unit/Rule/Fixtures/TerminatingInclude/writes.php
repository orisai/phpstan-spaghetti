<?php
/**
 * @orisai-spaghetti-var-out int $row
 * @orisai-spaghetti-var-out int $left
 * @orisai-spaghetti-var-out int $kept
 * @orisai-spaghetti-var-out int $caught
 */
$row = rand(0, 1) === 1 ? 1 : str_repeat('x', rand(1, 3));
if (rand(0, 1) === 1) {
	$row = 'stopped';
	require __DIR__ . '/die.php';
	$row = 1;
}

$left = rand(0, 1) === 1 ? 1 : str_repeat('x', rand(1, 3));
if (rand(0, 1) === 1) {
	$left = 'stopped';
	require __DIR__ . '/die.php';
}

$kept = 1;
if (rand(0, 1) === 1) {
	$kept = 'thrown';
	require __DIR__ . '/throws.php';
}

$caught = 1;
try {
	$caught = 'caught';
	require __DIR__ . '/throws.php';
} catch (RuntimeException $e) {
}
