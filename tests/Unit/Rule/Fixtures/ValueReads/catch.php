<?php
$title = 'x';
include __DIR__ . '/part.php';
try {
	random_int(0, 1);
} catch (Exception $result) {
}

var_dump($result);
