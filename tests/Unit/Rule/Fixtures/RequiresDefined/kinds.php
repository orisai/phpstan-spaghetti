<?php
if (rand(0, 1) === 1) {
	[$listed] = [1];
	$bound = &$referenced;
	static $static = 1;
	global $global;
	$closure = static function () use (&$captured): void {
		$captured = 1;
	};
	preg_match('~a~', 'a', $matches['all']);
}

foreach ($_GET as $looped) {
}

try {
	random_int(1, 2);
} catch (Exception $caught) {
}

var_dump($listed);
var_dump($referenced);
var_dump($static);
var_dump($global);
var_dump($captured);
var_dump($matches);
var_dump($looped);
var_dump($caught);
