<?php declare(strict_types = 1);

use Nette\Forms\Form;
use function PHPStan\dumpType;

$form = new Form();
$form->addText('email');
if (isset($_GET['extra'])) {
	include __DIR__ . '/handler.php';
}

dumpType($form['extra']);
dumpType($form['email']);
