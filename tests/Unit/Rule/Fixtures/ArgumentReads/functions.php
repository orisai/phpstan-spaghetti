<?php

function argumentReadsShow(string $value): void
{
	echo $value;
}

/**
 * @param-out int $value
 */
function argumentReadsBump(int &$value): void
{
	$value++;
}

final class ArgumentReadsHelper
{

	public function __construct(string $value)
	{
		echo $value;
	}

	public static function shout(string $value): void
	{
		echo $value;
	}

}

final class ArgumentReadsPage
{

	public function render(): void
	{
		$title = 'x';
		include __DIR__ . '/part.php';
		$this->show($result);
	}

	public function show(string $value): void
	{
		echo $value;
	}

}
