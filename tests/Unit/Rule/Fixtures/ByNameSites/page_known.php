<?php
$name = 'other';
$$name = 1;
extract(['another' => 2]);
$GLOBALS['third'] = 3;
include __DIR__ . '/needs.php';
include __DIR__ . '/declares.php';
