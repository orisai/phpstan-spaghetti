<?php

foreach ([1, 2, 3] as $item) {
	include_once __DIR__ . ($item === 1 ? "/leaves_once.php" : "/leaves_twice.php");
}
