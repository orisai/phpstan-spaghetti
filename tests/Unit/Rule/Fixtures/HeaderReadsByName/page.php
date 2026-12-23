<?php
$read = $unread = $assigned = $deep = $deepName = $known = $named = $keyed = $viaFunction = $twice = $local = 1;
include __DIR__ . '/include.php';
include __DIR__ . '/outer.php';
include __DIR__ . '/outerName.php';
include __DIR__ . '/variable.php';
include __DIR__ . '/compacted.php';
include __DIR__ . '/defined.php';
include __DIR__ . '/globals.php';
include __DIR__ . '/key.php';
include __DIR__ . '/evaluated.php';
include __DIR__ . '/extracted.php';
include __DIR__ . '/declared.php';
include __DIR__ . '/loaded.php';
include __DIR__ . '/twice.php';
include __DIR__ . '/before.php';
function render(string $file): void
{
	$local = $deepLocal = 1;
	include __DIR__ . '/localInclude.php';
	include __DIR__ . '/localName.php';
	include __DIR__ . '/localKey.php';
	include __DIR__ . '/localDeep.php';
}
