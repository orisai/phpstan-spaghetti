<?php
$count = 5;
$title = rand(0, 1) === 1 ? 'x' : null;
$wide = 1;
if (rand(0, 1) === 1) {
	$maybe = 1;
}

$missing = 2;
include __DIR__ . '/header.php';

function render(int $count, string $title): void
{
	$wide = null;
	$maybe = 4;
	$missing = 5;
	include __DIR__ . '/header.php';
}
