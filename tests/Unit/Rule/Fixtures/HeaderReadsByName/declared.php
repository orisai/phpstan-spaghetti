<?php
/** @var int $viaFunction */
function anyGlobal(string $name): void
{
	global $$name;
}
anyGlobal('a');
