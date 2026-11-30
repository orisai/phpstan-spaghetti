<?php
/**
 * @var string|null $input
 * @var-out int $label
 */
$label = 'first';
$value = $input ?? throw new RuntimeException('No input.');
$label = 'second';
$other = $value ?: throw new RuntimeException('Empty input.');
$label = 'third';
$never = fn () => throw new LogicException();
$label = 'fourth';
if (strlen($value) > 3 || throw new LogicException()) {
	$label = 1;
}

$label = 'fifth';
try {
	$caught = $input ?? throw new RuntimeException();
} catch (RuntimeException $e) {
}

$label = 'sixth';
try {
	$uncaught = $input ?? throw new LogicException();
} catch (RuntimeException $e) {
}

$label = 2;
