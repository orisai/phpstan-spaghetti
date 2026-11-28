<?php declare(strict_types = 1);

use function PHPStan\dumpType;

dumpType($form);
dumpType($form['email']);
dumpType($form['agree']);
dumpType($form['nope']);
if ($form->isSuccess()) {
	$values = $form->getValues();
	dumpType($values);
	dumpType($values->agree);
}
