<?php

final class SpaghettiRenderer
{

	public string $name = 'renderer';

	public function render(int $count): void
	{
		include __DIR__ . '/template.php';
		\PHPStan\Testing\assertType("'from template'", $fromTemplate);
	}

}

function spaghettiGlobal(): void
{
	include __DIR__ . '/uses_global.php';
}
