<?php
/** @var int $a */
echo $a;
echo $undeclared;
$assigned = 'x';
/** @var int $assigned */
echo $assigned;

function rulesInFunction(): void
{
	/** @var int $a */
	echo $a;
}
