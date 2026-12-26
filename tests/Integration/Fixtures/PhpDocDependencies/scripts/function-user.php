<?php

include __DIR__ . '/functions.php';
$returned = f_returned();
$specific = f_specific();
$mapped = f_mapped(static fn ($value) => $value);
$bound = f_bound();
f_output($output);
try {
	f_thrown();
	$caught = 'none';
} catch (RuntimeException $e) {
	$caught = 'one';
}
$asserted = anything();
f_asserted($asserted);
$remembered = f_remembered() !== null ? f_remembered() : 'null';
include __DIR__ . '/seen.php';
