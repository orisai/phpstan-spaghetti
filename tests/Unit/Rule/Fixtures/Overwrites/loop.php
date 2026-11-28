<?php

use Tests\OriPhpstan\Spaghetti\Unit\Rule\Fixtures\Overwrites\Filler;

/**
 * @var int $declared
 * @var-out int $declared
 * @var-out int $total
 */
include __DIR__ . '/reset.php';
include_once __DIR__ . '/reset_once.php';
include_once __DIR__ . '/reset_twice.php';
$name = 'loop';
$total = 0;
foreach ([1, 2] as $i => $value) {
	$total += $value;
}

sort($passed);
$fn = $_GET['f'];
$fn($dyn);
(new Filler())->fill($viaMethod);
Filler::fillStatic($viaStatic);
new Filler($viaNew);
echo $kept;
unset($gone);
if (rand(0, 1) === 1) {
	$sometimes = 'b';
	preg_match('/x/', 'x', $matches);
}

if (rand(0, 1) === 1) {
	return;
}

include __DIR__ . '/reset_late.php';
$declared = 2;

