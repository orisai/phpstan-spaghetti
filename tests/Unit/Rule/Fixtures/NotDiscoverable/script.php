<?php

function includePath(): string
{
	return __DIR__ . '/target.php';
}

include __DIR__ . '/target.php';
include dirname(__FILE__) . '/target.php';
include 'target.php';
$name = rand(0, 1) === 1 ? 'target.php' : 'other.php';
include __DIR__ . '/' . $name;
include $_GET['page'];
include includePath();
$file = (string) rand();
require_once __DIR__ . "/$file.php";
