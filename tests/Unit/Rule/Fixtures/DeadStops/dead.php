<?php
/**
 * @var string $s
 * @var-out int $label
 */
$label = 'text';
if (!is_string($s)) {
	throw new RuntimeException();
}

$label = 1;
