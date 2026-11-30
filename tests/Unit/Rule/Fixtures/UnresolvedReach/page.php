<?php
$path = (string) rand(0, 1);
include __DIR__ . '/out.php';
include __DIR__ . '/gone.php';
include __DIR__ . '/outside_page.php';
$only = 'x';
include __DIR__ . '/only.php';
echo $row, $kept, $gone, $other, $only;
