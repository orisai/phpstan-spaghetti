<?php

$config = 'a';

/** @return list<int> */
function ids()
{
	return [1];
}

function total($a)
{
	return $a;
}

function fill(&$out, $in)
{
	$out = $in;
}

function told()
{
	return 'told';
}

function again()
{
	include_once __DIR__ . '/functions.php';
}
