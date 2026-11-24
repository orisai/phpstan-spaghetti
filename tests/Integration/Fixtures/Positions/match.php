<?php declare(strict_types = 1);

$x = rand(0, 3);
return match (true) {
	$x > 1 => include __DIR__ . '/value.php',
	default => 0,
};

