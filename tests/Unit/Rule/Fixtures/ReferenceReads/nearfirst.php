<?php

function referenceReadsNearFirst(): void
{
	$title = 'x';
	include __DIR__ . '/part.php';
	referenceReadsChain4($result);
}

function referenceReadsDeepSecond(): void
{
	$title = 'x';
	include __DIR__ . '/part.php';
	referenceReadsChain1($result);
}
