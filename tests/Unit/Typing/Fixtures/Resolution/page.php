<?php

require_once __DIR__ . '/init.php';
$title = 'Title';
include SPAGHETTI_APP_DIR . '/parts/a.php';
include SPAGHETTI_PARTS . '/b.php';
include SPAGHETTI_NESTED . '/c.php';
include \Spaghetti\Resolution\Paths::Parts . '/d.php';
include \Spaghetti\Resolution\Paths::Nested . '/f.php';
