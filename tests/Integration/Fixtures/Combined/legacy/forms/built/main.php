<?php declare(strict_types = 1);

use Nette\Forms\Form;
use function OriPhpstan\Nette\Forms\Testing\dumpComponent;
use function PHPStan\dumpType;

$form = new Form();
$form->addText('email');
$form->addSubmit('send');
dumpComponent($form, null, false);
include __DIR__ . '/handler.php';
dumpType($form);
dumpType($form['email']);
dumpType($form['late']);
dumpType($form['nope']);
dumpType($form->getValues());
dumpComponent($form, null, false);
