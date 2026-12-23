<?php
$inner = static function (): void {
	include __DIR__ . '/inner.php';
};
$inner();
