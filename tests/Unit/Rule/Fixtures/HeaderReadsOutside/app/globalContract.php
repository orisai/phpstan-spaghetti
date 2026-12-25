<?php
/** @var int $globalContract */
function loadglobalContract(): void
{
	include __DIR__ . '/../outside/contract.php';
}
loadglobalContract();
