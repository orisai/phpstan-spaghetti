<?php
$GLOBALS['needed'] = 1;
include __DIR__ . '/needs.php';
include __DIR__ . '/declares.php';
$GLOBALS[$_GET['key']] = 1;
include __DIR__ . '/declares.php';
