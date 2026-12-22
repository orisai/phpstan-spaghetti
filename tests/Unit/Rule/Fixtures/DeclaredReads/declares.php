<?php
/**
 * @var int $input
 * @var int $includer
 * @orisai-spaghetti-var-optional int $optional
 */
$input++;
echo $optional ?? 0;
echo $includer;
$undeclared++;
