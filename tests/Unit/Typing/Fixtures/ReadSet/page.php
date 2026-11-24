<?php

$deep = 'deep';
$unused = 'unused';
$named = 'named';
include __DIR__ . '/middle.php';
include __DIR__ . '/by_name.php';
\PHPStan\Testing\assertType("'deep'", $deep);
\PHPStan\Testing\assertType("'unused'", $unused);
