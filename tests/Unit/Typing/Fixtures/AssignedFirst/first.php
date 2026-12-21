<?php

$title = 'first';
$shared = 1;
include __DIR__ . '/conditional.php';
\PHPStan\Testing\assertType("'conditional'|'first'", $title);
include __DIR__ . '/template.php';
\PHPStan\Testing\assertType("'template'", $title);
