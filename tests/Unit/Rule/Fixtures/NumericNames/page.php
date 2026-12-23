<?php
echo count(compact('1'));
echo count(compact(['2', ['12']]));
echo count(call_user_func('compact', '3'));
echo $GLOBALS['4'];
$GLOBALS['5'] = 1;
$fifth = &$GLOBALS['5'];
echo ${'6'};
${'7'} = 1;
$name = '8';
$$name = 1;
echo $$name;
extract(['9' => 1, 'ten' => 10]);
echo count(compact($name));
$closure = static function (): void {
	global ${'11'};
	echo $GLOBALS['11'];
};
$closure();
include __DIR__ . '/part.php';
include __DIR__ . '/numeric.php';
include __DIR__ . '/through.php';
include __DIR__ . '/part.php';
include __DIR__ . (rand(0, 1) === 1 ? '/numeric.php' : '/part.php');
include __DIR__ . '/part.php';
