<?php
if (rand(0, 1) === 1) {
	include __DIR__ . '/clears.php';
}

echo $cleared;
include __DIR__ . '/maybe.php';
echo $maybe;
include __DIR__ . '/byName.php';
echo $known;
echo $unknown;
