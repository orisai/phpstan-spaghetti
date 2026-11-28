<?php declare(strict_types = 1);

use Nette\Forms\Form;
use function PHPStan\dumpType;

$form = new Form();
$form->addText('email');
include_once __DIR__ . '/handler.php';
include_once __DIR__ . '/handler.php';
dumpType($form['once']);
