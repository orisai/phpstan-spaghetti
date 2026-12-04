<?php

$flag = true;
try {
	require __DIR__ . '/context.php';
} catch (LogicException $e) {
}

$flag = false;
require __DIR__ . '/context.php';
