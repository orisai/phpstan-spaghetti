<?php
include __DIR__ . '/unset.php';
include __DIR__ . '/unsetMaybe.php';
include __DIR__ . '/assignedMaybe.php';
if (rand(0, 1) === 1) {
	$passed = 1;
}

include __DIR__ . '/argued.php';
if (rand(0, 1) === 1) {
	$codes = ['a', 'b'];
	$found = $extracted = $settings = 1;
	$object = new stdClass();
}

include __DIR__ . '/arguedThrough.php';
include __DIR__ . '/unresolved.php';
include __DIR__ . '/extracted.php';
include __DIR__ . '/offset.php';
include __DIR__ . '/property.php';
