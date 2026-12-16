<?php
$title = 'x';
include __DIR__ . '/part.php';
$f = function () {
	return $result ?? 'own';
};
var_dump($f());
