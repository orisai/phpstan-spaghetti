<?php
/**
 * @var-out string $bound
 * @var-out string $kept
 * @var-out string $shared
 */
$bound = 'ok';
$alias = &$bound;
$alias = 1;
$kept = 'ok';
static $kept;
$shared = 'ok';
global $shared;
