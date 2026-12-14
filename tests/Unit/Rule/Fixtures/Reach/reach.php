<?php
/**
 * @orisai-spaghetti-var-out int $row
 * @orisai-spaghetti-var-out int $over
 * @orisai-spaghetti-var-out int $looped
 * @orisai-spaghetti-var-out int $passed
 */
if (rand(0, 1) === 1) {
	$row = null;
	exit;
}

if (rand(0, 1) === 1) {
	$row = false;
	stop();
}

$row = rand(0, 1) === 1 ? 1 : null;
$over = null;
if (rand(0, 1) === 1) {
	$over = 1;
} else {
	$over = null;
}

$passed = 'z';
echo strlen($passed);
$looped = 1;
foreach ([1, 2] as $value) {
	if ($value === 2) {
		return;
	}

	$looped = 'b';
}

$looped = 2;
