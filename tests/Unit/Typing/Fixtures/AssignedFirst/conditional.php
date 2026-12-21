<?php

if (rand(0, 1) === 1) {
	$title = 'conditional';
}

echo $title . $shared;

\PHPStan\Testing\assertType("2|'conditional'|'first'", $title);
