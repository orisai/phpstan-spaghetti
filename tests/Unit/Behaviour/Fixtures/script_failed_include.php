<?php
$result = @include __DIR__ . '/does-not-exist.php';
var_export($result);
echo '|';
$error = null;
set_error_handler(static function (int $severity, string $message) use (&$error): bool {
	$error = $severity;

	return true;
});
include __DIR__ . '/does-not-exist.php';
restore_error_handler();
echo $error === E_WARNING ? 'warning' : 'other';
echo '|continued';
