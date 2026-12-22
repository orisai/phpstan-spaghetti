<?php
/**
 * @var int $viaGlobal
 * @var int $viaGlobals
 * @var int $viaDeclared
 * @var int $unread
 */
function known(): void
{
	include __DIR__ . '/reads.php';
}
known();
