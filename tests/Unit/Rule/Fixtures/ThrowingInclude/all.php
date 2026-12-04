<?php

$error = new LogicException();
foreach (['rethrow', 'any', 'mixed', 'caught', 'either', 'contexts', 'returns', 'exits'] as $name) {
	try {
		require __DIR__ . '/' . $name . '.php';
	} catch (Throwable $e) {
	}
}
