<?php
$count = 1;
include __DIR__ . '/out.php';
echo $title, $leaked, $count;
include __DIR__ . '/bad.php';
echo $result, $maybe, $wrong, $never;
include __DIR__ . '/returns.php';
echo $value;
$total = 5;
include __DIR__ . '/inout.php';
include __DIR__ . '/inout_bad.php';
echo $total;
include __DIR__ . '/invalid.php';
include __DIR__ . '/open.php';
echo $opened;
