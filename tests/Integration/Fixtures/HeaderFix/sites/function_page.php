<?php

function render(): void
{
	$inFunction = 1;
	include __DIR__ . '/function.php';
	echo $rendered;
}
