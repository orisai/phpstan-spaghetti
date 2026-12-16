<?php

function referenceReadsFill(&$value): void
{
	$value = 1;
}

function referenceReadsTrim(&$value): void
{
	$value = trim($value);
}

function referenceReadsMaybe(&$value): void
{
	if (rand(0, 1) === 1) {
		$value = 1;
	}
}

function referenceReadsKeep(&$value, bool $keep): void
{
	if (!$keep) {
		$value = 0;
	}

	echo $value;
}

function referenceReadsForward(&$value): void
{
	referenceReadsTrim($value);
}

function referenceReadsForwardFill(&$value): void
{
	referenceReadsFill($value);
}

function referenceReadsPing(&$value, int $count): void
{
	if ($count > 0) {
		referenceReadsPong($value, $count - 1);
	} else {
		$value = 1;
	}
}

function referenceReadsPong(&$value, int $count): void
{
	referenceReadsPing($value, $count);
}

function referenceReadsEach(&$value): void
{
	foreach ($value as $item) {
		echo $item;
	}

	$value = [];
}

function referenceReadsAppend(&$value): void
{
	$value[] = 1;
}

function referenceReadsSuffix(&$value): void
{
	$value .= 'x';
}

function referenceReadsChain1(&$value): void
{
	referenceReadsChain2($value);
}

function referenceReadsChain2(&$value): void
{
	referenceReadsChain3($value);
}

function referenceReadsChain3(&$value): void
{
	referenceReadsChain4($value);
}

function referenceReadsChain4(&$value): void
{
	referenceReadsChain5($value);
}

function referenceReadsChain5(&$value): void
{
	referenceReadsTrim($value);
}

function referenceReadsGoto(&$value): void
{
	goto read;
	read:
	echo $value;
}

function referenceReadsAlias(&$value): void
{
	$copy = &$value;
	echo $copy;
}

function referenceReadsDynamic(&$value, string $name): void
{
	echo $$name;
}

final class ReferenceReadsTools
{

	public static function fill(&$value): void
	{
		$value = 1;
	}

	public static function trim(&$value): void
	{
		$value = trim($value);
	}

}

final class ReferenceReadsPage
{

	public function filled(): void
	{
		$title = 'x';
		include __DIR__ . '/part.php';
		$this->fill($result);
		echo $result;
	}

	public function trimmed(): void
	{
		$title = 'x';
		include __DIR__ . '/part.php';
		$this->trim($result);
	}

	private function fill(&$value): void
	{
		$value = 1;
	}

	private function trim(&$value): void
	{
		$value = trim($value);
	}

}

abstract class ReferenceReadsSource
{

	public function render(): void
	{
		$title = 'x';
		include __DIR__ . '/part.php';
		$this->fill($result);
		echo $result;
	}

	abstract protected function fill(&$value): void;

}

class ReferenceReadsOverridable
{

	public function render(): void
	{
		$title = 'x';
		include __DIR__ . '/part.php';
		$this->fill($result);
	}

	public function fill(&$value): void
	{
		$value = trim($value);
	}

}
