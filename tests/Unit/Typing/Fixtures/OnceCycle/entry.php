<?php

$fromEntry = 1;
include_once __DIR__ . '/a.php';
\PHPStan\Testing\assertType("'b'", $fromB);
