<?php
$direct = $deep = $global = $either = $static = $missing = $assigned = $read = $twice = 1;
include __DIR__ . '/direct.php';
include __DIR__ . '/deep.php';
include __DIR__ . '/function.php';
include __DIR__ . '/either.php';
include __DIR__ . '/static.php';
include __DIR__ . '/missing.php';
include __DIR__ . '/assigned.php';
include __DIR__ . '/read.php';
include __DIR__ . '/twice.php';
function render(): void
{
	$local = 1;
	include __DIR__ . '/local.php';
}
