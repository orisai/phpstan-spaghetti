<?php
if (rand(0, 1) === 1) {
	$listed = $referenced = $static = $global = $captured = $matches = $looped = $caught = 1;
	$maybe = $known = $optional = 1;
	$required = 1;
}

include __DIR__ . '/kinds.php';
include __DIR__ . '/includes.php';
include __DIR__ . '/required.php';
include __DIR__ . '/optional.php';
