<?php
/**
 * @var int $count
 * @var int|string $wide
 * @var string $title
 * @var list<int> $items
 * @var int $gone
 * @var int $counter
 */
echo $count, $wide, $title, $gone, $counter, count($items);
$count = 'many';
$wide = 2;
if (rand(0, 1) === 1) {
	$title = null;
}
$items[] = 'x';
$counter++;
$counter .= 'x';
foreach (['a'] as $count) {
}
unset($gone);
$fresh = 'new';
$count = $_GET['count'];
$count = $title;

function render(): void
{
	$count = 'in a function';
	echo $count;
}

$callback = static function (): void {
	$count = 'in a closure';
	echo $count;
};
$arrow = static fn (): string => $count = 'in an arrow function';
include __DIR__ . '/sub.php';
