<?php

use PHPStan\TrinaryLogic;
use function PHPStan\Testing\assertType;
use function PHPStan\Testing\assertVariableCertainty;

function spaghettiConditionalAssignedInABranch(): void
{
	$count = 5;
	$target = 'parts/a.php';
	if (rand(0, 1) === 1) {
		$target = 'parts/b.php';
	}

	include __DIR__ . '/' . $target;
	assertType("'a'|'b'", $from);
	assertVariableCertainty(TrinaryLogic::createMaybe(), $onlyA);
}

function spaghettiConditionalSwitch(int $which): void
{
	$count = 6;
	switch ($which) {
		case 1:
			$name = 'a';
			break;
		default:
			$name = 'b';
	}

	include __DIR__ . "/parts/$name.php";
	assertType("'a'|'b'", $from);
}

function spaghettiConditionalShortTernaryOfAVariable(): void
{
	$count = 7;
	$chosen = rand(0, 1) === 1 ? 'parts/b.php' : '';
	$target = $chosen ?: 'parts/a.php';
	include __DIR__ . '/' . $target;
	assertType("'a'|'b'", $from);
}

function spaghettiConditionalCoalesce(): void
{
	$count = 8;
	$map = rand(0, 1) === 1 ? ['page' => 'parts/b.php'] : [];
	$target = $map['page'] ?? 'parts/a.php';
	include __DIR__ . '/' . $target;
	assertType("'a'|'b'", $from);
}
