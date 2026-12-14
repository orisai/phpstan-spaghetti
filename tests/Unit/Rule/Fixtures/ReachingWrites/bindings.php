<?php
/**
 * @orisai-spaghetti-var-out string $bound
 * @orisai-spaghetti-var-out string $kept
 * @orisai-spaghetti-var-out string $shared
 */
$bound = 'ok';
$alias = &$bound;
$alias = 1;
$kept = 'ok';
static $kept;
$shared = 'ok';
global $shared;
