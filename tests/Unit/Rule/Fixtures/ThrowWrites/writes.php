<?php
/**
 * @var string $input
 * @var-out DateTimeImmutable $row
 * @var-out int $a
 * @var-out int $b
 * @var-out int $m
 * @var-out int $t
 * @var-out int $c
 */
$a = $b = $m = $t = $c = 0;
$row = false;
($row = DateTimeImmutable::createFromFormat('Y', $input))
	|| throw new RuntimeException();
$a = $b = false;
$a = strpos($input, 'a') and $b = strpos($input, 'b')
	or throw new RuntimeException();
$matched = match (true) {
	($m = strpos($input, 'm')) === false => throw new RuntimeException(),
	default => 1,
};
$value = $input === ''
	? 0
	: (($t = strpos($input, 't')) !== false ? $t : throw new RuntimeException());
$c = 'early';
$input === '' || $c = 1;
