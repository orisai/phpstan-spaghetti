<?php declare(strict_types = 1);

/**
 * @var string $title
 */
// kept comment
drop();
$a = 'old';
include __DIR__ . '/part.php';
drop();
$b = 'old';
if ($a !== '') include __DIR__ . '/part.php';
if ($a !== '') {
	include __DIR__ . '/part.php';
	drop();
}
$c = include __DIR__ . '/part.php';
function f(): void
{
	$x = 'old';
	include __DIR__ . '/part.php';
	echo 'old';
}
echo $a . $b . 'old';
drop();
