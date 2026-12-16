<?php

function referenceReadsDeepFirst(): void
{
	$title = 'x';
	include __DIR__ . '/part.php';
	referenceReadsChain1($result);
}

function referenceReadsNearSecond(): void
{
	$title = 'x';
	include __DIR__ . '/part.php';
	referenceReadsChain4($result);
}
