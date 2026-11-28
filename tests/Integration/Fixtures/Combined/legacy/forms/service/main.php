<?php declare(strict_types = 1);

use function OriPhpstan\Nette\Forms\Testing\dumpComponent;
use function PHPStan\dumpType;

require_once __DIR__ . '/bootstrap.php';
$form = $factory->create()->createForm();
dumpType($factory);
dumpType($form['email']);
dumpComponent($form, null, false);
include __DIR__ . '/render.php';
dumpType($form['agree']);
