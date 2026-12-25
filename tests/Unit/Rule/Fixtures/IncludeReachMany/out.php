<?php
/** @orisai-spaghetti-var-out int $value */
$file = ['a.php', 'b.php', 'c.php', 'd.php'][rand(0, 3)];
include __DIR__ . '/' . $file;
