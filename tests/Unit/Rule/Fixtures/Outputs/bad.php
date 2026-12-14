<?php
/**
 * @orisai-spaghetti-var-out int $result
 * @orisai-spaghetti-var-out string $maybe
 * @orisai-spaghetti-var-out string $wrong
 * @orisai-spaghetti-var-out string $never
 */
$result = 'one';
$result = 1;
if (rand(0, 1) === 1) {
	$maybe = 'x';
}
$wrong = rand(0, 1) === 1 ? 'x' : null;
