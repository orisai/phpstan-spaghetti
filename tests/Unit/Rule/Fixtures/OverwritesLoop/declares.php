<?php

/**
 * @var int $item
 * @orisai-spaghetti-var-optional string $label
 */
$label ??= "";
if (rand(0, $item) > 1) {
	$label = "more";
}

if (rand(0, $item) > 1) {
	echo $label;
}
