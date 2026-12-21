<?php
/**
 * @var int $overwritten
 * @var int $branch
 * @var int $counter
 * @var list<int> $appended
 * @var int $beforeInclude
 * @var int $afterInclude
 * @var int $looped
 * @var int $captured
 * @var int $guarded
 */
include __DIR__ . '/before.php';
$beforeInclude = 1;
$afterInclude = 1;
include __DIR__ . '/after.php';
$overwritten = 1;
echo $overwritten;
if (rand(0, 1) === 1) {
	$branch = 1;
}
echo $branch;
$counter = $counter + 1;
$appended[] = 1;
foreach ([1, 2] as $item) {
	$looped = $item;
}
echo $looped;
$read = fn () => $captured;
$captured = 1;
echo $captured;
$guarded = 1;
echo $guarded ?? 0;
