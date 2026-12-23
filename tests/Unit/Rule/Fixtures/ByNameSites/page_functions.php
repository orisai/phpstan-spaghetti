<?php
extract($_GET);
function plain(): void
{
	include __DIR__ . '/needs.php';
}

function named(array $row): void
{
	include __DIR__ . '/needs.php';
	extract($row);
	include __DIR__ . '/needs.php';
	include __DIR__ . '/declares.php';
}

function writesGlobal(): void
{
	$GLOBALS['needed'] = 1;
	include __DIR__ . '/needs.php';
}

function closures(array $row): void
{
	extract($row);
	$plain = static function (): void {
		include __DIR__ . '/needs.php';
	};
	$named = static function () use ($row): void {
		extract($row);
		include __DIR__ . '/needs.php';
	};
	$plain();
	$named();
}

final class ByNameSitesMethods
{

	public function named(string $name): void
	{
		$$name = 1;
		include __DIR__ . '/needs.php';
	}

	public function plain(): void
	{
		include __DIR__ . '/needs.php';
	}

}
