<?php
$input = rand(0, 1) === 1 ? '2020' : 'abc';
include __DIR__ . '/writes.php';
echo $row, $a, $b, $m, $t, $c;
