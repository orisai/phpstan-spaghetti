<?php declare(strict_types = 1);

use Nette\Forms\Form;

$form = new Form();
$form->addInteger('age');
include __DIR__ . '/fields.php';
