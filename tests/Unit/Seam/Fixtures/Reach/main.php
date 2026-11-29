<?php
require __DIR__ . '/consts.php';
$form = 1;
include __DIR__ . '/parts/reads.php';
include_once __DIR__ . '/parts/reads.php';
$which = rand(0, 1) === 1 ? 'reads' : 'other';
include __DIR__ . "/parts/$which.php";
include PARTS . '/chain.php';
include __DIR__ . '/parts/banner.html';
include __DIR__ . '/parts/by_name.php';
include $_GET['page'];
function render(): void
{
	include __DIR__ . '/parts/reads.php';
}

class Page
{

	public function render(): void
	{
		include __DIR__ . '/parts/this.php';
	}

}

include __DIR__ . '/outside/contract.php';
include __DIR__ . '/outside/plain.php';
include rand(0, 1) === 1 ? __DIR__ . '/parts/other.php' : __DIR__ . '/parts/reads.php';
