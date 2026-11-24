<?php

$a = rand(0, 1);
if ($a === 1) {
	include __DIR__ . '/ends.php';
	echo 'in block';
}

$x = include __DIR__ . '/ends.php';
echo $x;
