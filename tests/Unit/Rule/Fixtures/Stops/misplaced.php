<?php
/** @var int $plain */
$plain = 1;
/** @orisai-spaghetti-var-out int $later */
$later = 1;

function misplaced(): void
{
	/** @orisai-spaghetti-var-out int $inner */
	$inner = 1;
	/** @orisai-spaghetti-var-optional int $optional */
	$optional = 2;
}
