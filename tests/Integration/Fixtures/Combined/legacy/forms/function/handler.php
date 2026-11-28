<?php declare(strict_types = 1);

use function PHPStan\dumpType;

dumpType($form);
dumpType($form['email']);
$form->addText('late');
