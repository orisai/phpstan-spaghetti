<?php declare(strict_types = 1);

// Writes composer.php74.json: the project's composer.json resolved for PHP 7.4 (make profile-php74).
$root = dirname(__DIR__);
$composer = json_decode((string) file_get_contents($root . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
$composer['config']['platform']['php'] = '7.4.33';
file_put_contents(
	$root . '/composer.php74.json',
	json_encode($composer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n",
);
