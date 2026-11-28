<?php
$i = 0;
$name = 'page';
$kept = 'k';
$passed = [3, 1];
$gone = 1;
$sometimes = 'a';
$declared = 1;
include __DIR__ . '/loop.php';
echo $i, $name, $kept, $passed[0], $gone, $sometimes, $declared, $total;
