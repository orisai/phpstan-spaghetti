<?php

$count = 1;
$name = 'page';
$sometimes = 1;
$gone = 1;
$unread = 1;
$kept = 1;
$rewritten = 1;
$further = 1;
$declaredFurther = 1;
include __DIR__ . '/part.php';
$rewritten = 2;
echo $count, $name, $sometimes, $gone, $kept, $rewritten, $further, $declaredFurther;
