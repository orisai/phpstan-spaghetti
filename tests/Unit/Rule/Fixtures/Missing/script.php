<?php

include __DIR__ . "/missing.php";
$name = rand(0, 1) === 1 ? "script" : "gone";
include __DIR__ . "/$name.php";
require_once __DIR__ . "/sub/missing.php";
include __DIR__ . "/script.php";
