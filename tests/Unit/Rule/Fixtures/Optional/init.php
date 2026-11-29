<?php
/**
 * @var-optional bool $requiresLogin
 * @phpstan-var-optional int $limit
 */
$requiresLogin = $requiresLogin ?? false;
if (!isset($limit)) {
	$limit = 10;
}

echo $limit;
