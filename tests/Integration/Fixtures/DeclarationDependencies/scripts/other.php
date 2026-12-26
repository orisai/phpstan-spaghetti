<?php

include __DIR__ . '/functions.php';

final class Other
{

	use Names;

}

$name = Other::name();
$ids = ids();
include __DIR__ . '/part.php';
