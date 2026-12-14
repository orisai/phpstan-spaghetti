<?php
/**
 * @orisai-spaghetti-var-out int $cond
 * @orisai-spaghetti-var-out int $switched
 */
$cond = 1;
$switched = 1;
if (rand(0, 1) === 1) {
	echo 'first';
} elseif (($cond = rand(0, 1) === 1 ? 'a' : 2) === 'a') {
	return;
}

switch ($switched = rand(0, 1) === 1 ? 'b' : 3) {
	case 'b':
		$cond = 4;

		return;
}

$cond = 5;
$switched = 6;
