<?php

/** @var string $title */
$count = 5;
include __DIR__ . '/header.php';
$n = $count;
$label = 'new';
include __DIR__ . '/footer.php';
echo $title . $n . $label . (int) $total;
