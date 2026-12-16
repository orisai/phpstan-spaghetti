<?php
$title = 'x';
include __DIR__ . '/part.php';
$f = function () use ($result) {
	return $result;
};
var_dump($f());
