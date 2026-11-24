<?php
set_include_path(dirname(__DIR__) . '/path');
$results = [
	'bare' => include 'which.php',
	'onlyScript' => include 'only_script.php',
	'onlyCwd' => include 'only_cwd.php',
	'dot' => include './dot.php',
];
set_include_path('.');
$results['bareWithDotPath'] = include 'which.php';
chdir(dirname(__DIR__) . '/path');
$results['afterChdir'] = include './which.php';
define('ORISAI_SPAGHETTI_DIR', dirname(__DIR__));
$results['constant'] = include ORISAI_SPAGHETTI_DIR . '/path/which.php';
echo json_encode($results);
