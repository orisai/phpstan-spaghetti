<?php declare(strict_types = 1);

use Nette\Forms\Form;
use function PHPStan\dumpType;

$form = new Form();
$form->addText('email');
include __DIR__ . '/header.php';
dumpType($form['email']);
dumpType($form->getValues());
dumpType($form['nope']);
