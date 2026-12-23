<?php

$read = 1;
$unread = 1;
$gone = 1;
$removable = 1;
include __DIR__ . '/outputs.php';
echo $read;
echo $gone ?? 1;
echo $made;
