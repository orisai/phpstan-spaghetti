<?php
/** @var int $local */
function loadLocal(string $file): void
{
	include $file;
}
loadLocal('a.php');
include __DIR__ . '/localPart.php';
include __DIR__ . '/localPart.php';
