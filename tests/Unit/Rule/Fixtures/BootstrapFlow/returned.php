<?php
if (rand(0, 1) === 1) {
	$early = 1;
	return;
}

include __DIR__ . '/boot.php';
echo $db;
