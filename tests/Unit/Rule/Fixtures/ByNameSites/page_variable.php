<?php
$name = (string) $_GET['name'];
echo $$name;
echo strlen($$name);
unset($$name);
include __DIR__ . '/needs.php';
if (rand(0, 1) === 1) {
	$$name = 1;
} else {
	include __DIR__ . '/needs.php';
}

include __DIR__ . '/needs.php';
