<?php declare(strict_types = 1);

use Nette\Forms\Form;
use function PHPStan\dumpType;

function legacyFormsRender(): void
{
	$form = new Form();
	$form->addText('email');
	include __DIR__ . '/handler.php';
	dumpType($form['late']);
}

legacyFormsRender();
