<?php

$count = 7;
$title = 'y';
$wide = 'w';
include __DIR__ . '/header.php';
include __DIR__ . '/header_on_echo.php';
include __DIR__ . '/header_on_other_assignment.php';
include __DIR__ . '/header_on_assignment.php';
\PHPStan\Testing\assertType("'w'", $wide);
\PHPStan\Testing\assertType("'y'", $title);
$when = 'w';
include __DIR__ . '/header_on_namespace.php';
include __DIR__ . '/header_before_namespace.php';
