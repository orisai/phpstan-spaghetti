<?php
/**
 * @orisai-spaghetti-var-out DateTime $row
 * @orisai-spaghetti-var-out int $id
 * @orisai-spaghetti-var-out string $label
 * @orisai-spaghetti-var-out int $count
 */
$row = DateTime::createFromFormat('Y', '2020');
assert($row !== false);
$id = $_GET['id'];
$label = getenv('LABEL');
if (rand(0, 1) === 1) {
	$label = 'x';
}

$count = 0;
try {
	throw new RuntimeException();
} catch (RuntimeException $e) {
}

if (rand(0, 1) === 1) {
	$count = null;
	throw new LogicException();
}

$count = 1;
