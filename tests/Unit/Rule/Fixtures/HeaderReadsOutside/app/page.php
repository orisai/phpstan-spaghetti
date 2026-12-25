<?php
$direct = $deep = $global = $either = $static = $missing = $assigned = $read = $twice = 1;
$reads = $inFunction = $overwritten = $optional = $output = $undeclared = $contract = $licence = 1;
$byName = $further = $furtherGlobal = $invalid = $globalRead = $globalContract = $globalLocal = $globalByName = 1;
include __DIR__ . '/direct.php';
include __DIR__ . '/deep.php';
include __DIR__ . '/function.php';
include __DIR__ . '/either.php';
include __DIR__ . '/static.php';
include __DIR__ . '/missing.php';
include __DIR__ . '/assigned.php';
include __DIR__ . '/read.php';
include __DIR__ . '/twice.php';
include __DIR__ . '/reads.php';
include __DIR__ . '/inFunction.php';
include __DIR__ . '/overwritten.php';
include __DIR__ . '/optional.php';
include __DIR__ . '/output.php';
include __DIR__ . '/undeclared.php';
include __DIR__ . '/contract.php';
include __DIR__ . '/licence.php';
include __DIR__ . '/byName.php';
include __DIR__ . '/further.php';
include __DIR__ . '/furtherGlobal.php';
include __DIR__ . '/invalid.php';
include __DIR__ . '/globalRead.php';
include __DIR__ . '/globalContract.php';
include __DIR__ . '/globalLocal.php';
include __DIR__ . '/globalByName.php';
function render(): void
{
	$local = 1;
	include __DIR__ . '/local.php';
}
