<?php
/**
 * @var string $s
 * @orisai-spaghetti-var-out int $total
 */
$total = 0;
foreach ([1, 2] as $value) {
	$total += $value;
}

$known = 'native';
if (is_string($s)) {
	$known = 'phpDoc';
}

$dead = 1;
if (false) {
	$dead = 2;
}

echo 'end';
