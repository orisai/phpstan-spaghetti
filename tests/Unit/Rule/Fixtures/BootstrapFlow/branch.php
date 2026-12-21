<?php
if (rand(0, 1) === 1) {
	include __DIR__ . '/other.php';
} else {
	include __DIR__ . '/boot.php';
}

echo $db;
