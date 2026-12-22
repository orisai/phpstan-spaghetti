<?php
/** @var int $unread */
$load = static function (string $file): void {
	require $file;
};
function first(string $file): void
{
	include $file;
	include $file . '.php';
	include $file . '.html';
}
