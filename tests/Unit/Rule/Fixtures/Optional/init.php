<?php
/**
 * @orisai-spaghetti-var-optional bool $requiresLogin
 * @orisai-spaghetti-var-optional int $limit
 */
$requiresLogin = $requiresLogin ?? false;
if (!isset($limit)) {
	$limit = 10;
}

echo $limit;
