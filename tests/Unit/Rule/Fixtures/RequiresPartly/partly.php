<?php
/** @var int $declared */
if (rand(0, 1) === 1) {
	$assigned = 1;
	$offset['a'] = 1;
	preg_match('~a~', 'a', $written);
	include __DIR__ . '/defines.php';
}

$always = 1;
echo $declared;
echo $assigned;
var_dump($offset);
var_dump($written);
echo $included;
echo $always;
echo $assigned;
