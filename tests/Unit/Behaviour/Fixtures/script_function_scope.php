<?php

final class OrisaiSpaghettiRenderer
{

	public string $name = 'renderer';

	public function render(): string
	{
		include __DIR__ . '/uses_this.php';

		return $seenThis;
	}

}

function orisai_spaghetti_global(): string
{
	include __DIR__ . '/uses_global.php';

	return $localOnly;
}

function orisai_spaghetti_static(): int
{
	include __DIR__ . '/uses_static.php';

	return $callsSeen;
}

$globalCounter = 1;
echo (new OrisaiSpaghettiRenderer())->render(), '|';
echo orisai_spaghetti_global(), '|', $globalCounter, '|', isset($localOnly) ? 'leaked' : 'local', '|';
echo orisai_spaghetti_static(), orisai_spaghetti_static(), orisai_spaghetti_static();
