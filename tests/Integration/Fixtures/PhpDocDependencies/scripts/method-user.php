<?php

$documented = new Documented();
$returned = $documented->returned();
$specific = $documented->specific();
$mapped = $documented->mapped(static fn ($value) => $value);
$bound = $documented->bound();
$documented->output($output);
try {
	$documented->thrown();
	$caught = 'none';
} catch (RuntimeException $e) {
	$caught = 'one';
}
$asserted = anything();
$documented->asserted($asserted);
$remembered = $documented->remembered() !== null ? $documented->remembered() : 'null';
$magic = $documented->magic;
$made = $documented->made();
$limit = $documented::LIMIT;
$count = $documented->count;
$specificCount = $documented->specificCount;
$generic = $documented->generic;
$row = $documented->row;
include __DIR__ . '/../lib/foreign.php';
include __DIR__ . '/seen.php';
