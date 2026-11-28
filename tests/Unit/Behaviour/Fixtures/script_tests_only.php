<?php
error_reporting(E_ALL & ~E_NOTICE & ~E_WARNING);
$definedTested = 'a';
$nullable = 1;
include __DIR__ . '/../../Typing/Fixtures/WriteSet/tests.php';
$seen = [];
foreach (['isset', 'empty', 'coalesce', 'issetOffset', 'compacted', 'byReference', 'global', 'appended', 'offset', 'listed', 'foreachValue', 'caught', 'static', 'unset', 'definedTested', 'nestedTested', 'nestedWritten'] as $name) {
	$seen[$name] = array_key_exists($name, get_defined_vars()) ? gettype($$name) : 'undefined';
}

echo json_encode($seen);
