<?php declare(strict_types = 1);

require_once __DIR__ . '/init.php';
include __DIR__ . '/header.php';
$title = 'Page';
include __DIR__ . '/widget.php';
echo $heading . $count->items . $widget;
