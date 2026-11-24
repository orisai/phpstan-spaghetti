<?php
$a = rand(0, 1) === 1 ? 1 : null;
/** @var int $a */


\PHPStan\Testing\assertType('int', $a);
