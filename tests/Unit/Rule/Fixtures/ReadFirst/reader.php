<?php
if (rand(0, 1) === 1) {
	$branch = 2;
}

echo $branch;
foreach (array_filter([rand(0, 1)]) as $looped) {
}

echo $looped;
try {
	random_int(0, 1);
} catch (Exception $caught) {
}

echo $caught->getMessage();
$f = function () use ($used) {
	return $used;
};
$kept = 2;
echo $kept;
$assigned = 2;
include __DIR__ . '/inner.php';
