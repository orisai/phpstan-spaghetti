<?php

$count = 5;
include rand(0, 1) === 1 ? __DIR__ . '/int_header.php' : __DIR__ . '/string_header.php';
$which = rand(0, 1) === 1 ? 'int' : 'string';
include __DIR__ . "/{$which}_header.php";
