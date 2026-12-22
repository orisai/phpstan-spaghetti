<?php
/**
 * @var int $read
 * @var int $unread
 */
echo $read;
function load(string $file): void
{
	include $file;
}
