<?php
/**
 * @var-out int $result
 * @var-out string $maybe
 * @var-out string $wrong
 * @var-out string $never
 */
$result = 'one';
$result = 1;
if (rand(0, 1) === 1) {
	$maybe = 'x';
}
$wrong = rand(0, 1) === 1 ? 'x' : null;
