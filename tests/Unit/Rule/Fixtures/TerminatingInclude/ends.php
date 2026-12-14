<?php
/**
 * @orisai-spaghetti-var-out int $x
 */
echo $before;
$x = 'early';
require __DIR__ . '/die.php';
$x = 1;
echo $after;
return;
