<?php

$isset = 'set';
$empty = '';
$coalesce = 'coalesce';
$compacted = 'compacted';
$interpolated = 'interpolated';
$braced = 'braced';
$heredoc = 'heredoc';
$reference = ['r'];
$used = 'used';
$arrow = 'arrow';
$callback = static fn () => 'called';
$unrelated = 'unrelated';
include __DIR__ . '/constructs.php';
include __DIR__ . '/call_user_func.php';
