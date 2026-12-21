<?php

$title = 2;
$shared = 1;
include __DIR__ . '/conditional.php';
\PHPStan\Testing\assertType("2|'conditional'", $title);
include __DIR__ . '/template.php';
\PHPStan\Testing\assertType("'template'", $title);
