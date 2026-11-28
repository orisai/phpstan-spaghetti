<?php
include __DIR__ . '/bootstrap.php';
include __DIR__ . '/counter.php';
include __DIR__ . '/part.php';
$i++;
function inFunction(): void
{
	include __DIR__ . '/part.php';
	echo $result;
}
