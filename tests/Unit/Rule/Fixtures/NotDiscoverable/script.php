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
$thirtyTwo = ['t0.php', 't1.php', 't2.php', 't3.php', 't4.php', 't5.php', 't6.php', 't7.php', 't8.php', 't9.php', 't10.php', 't11.php', 't12.php', 't13.php', 't14.php', 't15.php', 't16.php', 't17.php', 't18.php', 't19.php', 't20.php', 't21.php', 't22.php', 't23.php', 't24.php', 't25.php', 't26.php', 't27.php', 't28.php', 't29.php', 't30.php', 't31.php'][rand(0, 31)];
include __DIR__ . '/' . $thirtyTwo;
$thirtyThree = ['t0.php', 't1.php', 't2.php', 't3.php', 't4.php', 't5.php', 't6.php', 't7.php', 't8.php', 't9.php', 't10.php', 't11.php', 't12.php', 't13.php', 't14.php', 't15.php', 't16.php', 't17.php', 't18.php', 't19.php', 't20.php', 't21.php', 't22.php', 't23.php', 't24.php', 't25.php', 't26.php', 't27.php', 't28.php', 't29.php', 't30.php', 't31.php', 't32.php'][rand(0, 32)];
include __DIR__ . '/' . $thirtyThree;
include rand(0, 1) === 1 ? __DIR__ . '/target.php' : __DIR__ . '/other.php';
include rand(0, 1) === 1 ? __DIR__ . '/target.php' : $_GET['page'];
$orNull = rand(0, 1) === 1 ? 'target.php' : null;
include __DIR__ . '/' . $orNull;
