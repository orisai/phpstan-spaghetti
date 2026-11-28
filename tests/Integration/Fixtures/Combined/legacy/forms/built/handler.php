<?php declare(strict_types = 1);

use function OriPhpstan\Nette\Forms\Testing\dumpComponent;
use function PHPStan\dumpType;

dumpType($form);
dumpComponent($form, null, false);
dumpType($form['email']);
dumpType($form['nope']);
dumpType($form->getValues());
dumpType($form->getValues()->email);
$form->addText('late');
dumpType($form['late']);
