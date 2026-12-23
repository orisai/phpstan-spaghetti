<?php
$plain = static fn () => include __DIR__ . '/needs.php';
extract($_GET);
$after = static fn () => include __DIR__ . '/needs.php';
$plain();
$after();
