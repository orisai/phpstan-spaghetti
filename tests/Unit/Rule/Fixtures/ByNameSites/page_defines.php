<?php
$name = 'needed';
$$name = 1;
extract(['declared' => 2]);
include __DIR__ . '/needs.php';
include __DIR__ . '/declares.php';
