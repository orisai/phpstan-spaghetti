<?php

$limit = strlen(__DIR__);
try {
	// Loads.
	include __DIR__ . ('new' !== '' ? '/guard.php' : '');
	include __DIR__ . ('new' !== '' ? '/guard.php' : '');
} catch (LogicException $e) {
	echo 'new';
} catch (RuntimeException $e) {
	echo 'new';
}
