<?php declare(strict_types = 1);

/**
 * @param-out int $value
 */
function spaghettiFlowPromise(&$value): void
{
	$value = 1;
}

function spaghettiFlowNoPromise(&$value): void
{
	$value = 1;
}

/**
 * @return never
 */
function spaghettiFlowStop(): void
{
	exit(1);
}
