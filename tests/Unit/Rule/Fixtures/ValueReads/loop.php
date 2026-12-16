<?php
$title = 'x';
$result = 0;
for ($n = 0; $n < 2; $n++) {
	var_dump($result);
	include __DIR__ . '/closed.php';
}
