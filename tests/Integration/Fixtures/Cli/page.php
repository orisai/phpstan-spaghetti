<?php

require_once __DIR__ . '/Account.php';
$user = new Account();
$user->name = 'Jane';
$user->unknown = 1;
$count = 5;
$gone = 'gone';
include __DIR__ . '/header.php';
\PHPStan\dumpType($title);
\PHPStan\dumpType($menu);
\PHPStan\dumpType($gone ?? null);
