<?php
/** @orisai-spaghetti-var-out int $value */
if (rand(0, 1) === 1) {
	$value = 1;
	return;
}
if (rand(0, 1) === 1) {
	return;
}
if (rand(0, 1) === 1) {
	exit;
}
$value = 2;
