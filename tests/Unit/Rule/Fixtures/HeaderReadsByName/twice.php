<?php
/** @var int $twice */
include __DIR__ . '/innerName.php';
function lost(string $file): void
{
	include $file;
}
include $_GET['file'];
var_dump(get_defined_vars());
