<?php

/** @var int $item */
$label = "";
if (rand(0, $item) > 1) {
	$label = "more";
}

if (rand(0, $item) > 1) {
	echo $label;
}
