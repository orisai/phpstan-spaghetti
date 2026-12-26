<?php

include __DIR__ . '/functions.php';
include __DIR__ . '/../lib/outside.php';
$outside = outside();
$ids = ids();
fill($filled, $read = 1);
$total = total(1);
$name = Repository::name();
$repository = new Repository();
$rows = $repository->rows();
$count = $repository->count;
$limit = Repository::LIMIT;
include __DIR__ . '/part.php';
