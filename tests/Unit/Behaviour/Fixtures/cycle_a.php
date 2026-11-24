<?php
$visits[] = 'a';
if (count($visits) < 5) {
	include __DIR__ . '/cycle_b.php';
}
