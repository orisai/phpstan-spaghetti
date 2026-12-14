<?php
/**
 * @orisai-spaghetti-var-out int $x
 */
$x = 'a';
while (rand(0, 1) === 1) {
	if (rand(0, 1) === 1) {
		throw new RuntimeException();
	}

	$x = 'a';
	strlen($x);
	include __DIR__ . '/loop_throw_inner.php';
}

$x = 1;
