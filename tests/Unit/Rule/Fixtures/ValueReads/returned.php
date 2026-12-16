<?php
$title = 'x';
include __DIR__ . '/part.php';
if (rand(0, 1) === 1) {
	$result = 2;
	return;
}

var_dump($result);
