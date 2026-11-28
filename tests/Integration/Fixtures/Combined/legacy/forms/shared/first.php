<?php declare(strict_types = 1);

use Nette\Forms\Form;

$form = new Form();
$form->addText('email');
include __DIR__ . '/fields.php';
