<?php declare(strict_types = 1);

/**
 * @var string $title
 */
// kept comment
drop();
$a = 'new';
include __DIR__ . '/part.php';
drop();
$b = 'new';
if ($a !== '') include __DIR__ . '/part.php';
if ($a !== '') {
	include __DIR__ . '/part.php';
}
$c = include __DIR__ . '/part.php';
function f(): void
{
	$x = 'new';
	include __DIR__ . '/part.php';
	echo 'new';
}
echo $a . $b . 'new';
drop();
