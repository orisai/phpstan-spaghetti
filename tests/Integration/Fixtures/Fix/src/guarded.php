<?php

$limit = strlen(__DIR__);
try {
	// Loads.
	include __DIR__ . ('old' !== '' ? '/guard.php' : '');
	include __DIR__ . ('old' !== '' ? '/guard.php' : '');
} catch (LogicException $e) {
	echo 'old';
} catch (RuntimeException $e) {
	echo 'old';
}
