<?php
$read = $unread = $viaGlobal = $viaGlobals = $viaDeclared = $nested = $local = 1;
include __DIR__ . '/header.php';
include __DIR__ . '/closure.php';
include __DIR__ . '/outer.php';
include __DIR__ . '/known.php';
function render(): void
{
	$local = 1;
	include __DIR__ . '/local.php';
}
