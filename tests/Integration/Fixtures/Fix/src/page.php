<?php

/** @var string $title */
$count = 5;
include __DIR__ . '/header.php';
$n = (int) $count;
$label = 'old';
include __DIR__ . '/footer.php';
echo $title . $n . $label . (int) $total;
