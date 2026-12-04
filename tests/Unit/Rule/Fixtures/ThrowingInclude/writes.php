<?php
/**
 * @var-out int $matching
 * @var-out int $supertype
 * @var-out int $other
 * @var-out int $any
 * @var-out int $exited
 * @var-out int $two
 * @var-out int $transitive
 */
$matching = 1;
try {
	$matching = 'matching';
	require __DIR__ . '/runtime.php';
} catch (RuntimeException $e) {
}

$supertype = 1;
try {
	$supertype = 'supertype';
	require __DIR__ . '/runtime.php';
} catch (Exception $e) {
}

$other = 1;
try {
	$other = 'other';
	require __DIR__ . '/runtime.php';
} catch (LogicException $e) {
	echo $needOther;
	$leakedOther = 1;
}

$any = 1;
try {
	$any = 'any';
	require __DIR__ . '/runtime.php';
} catch (Throwable $e) {
}

$exited = 1;
try {
	$exited = 'exited';
	require __DIR__ . '/exits.php';
} catch (Throwable $e) {
	echo $needExited;
	$leakedExited = 1;
}

$two = 1;
try {
	$two = 'two';
	require rand(0, 1) === 1 ? __DIR__ . '/runtime.php' : __DIR__ . '/logic.php';
} catch (LogicException $e) {
}

$transitive = 1;
try {
	$transitive = 'transitive';
	require __DIR__ . '/transitive.php';
} catch (LogicException $e) {
} finally {
	echo "cleanup";
}
