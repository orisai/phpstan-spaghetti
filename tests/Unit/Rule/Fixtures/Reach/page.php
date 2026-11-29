<?php
/**
 * @return never
 */
function stop()
{
	exit;
}

include __DIR__ . '/reach.php';
echo $row, $over, $looped, $passed;
