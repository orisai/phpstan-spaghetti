<?php
function orisai_spaghetti_form_in_function(callable $probe): array
{
	$seen = [];
	$form = new Nette\Forms\Form();
	$form->addText('email');
	include __DIR__ . '/handler.php';
	$seen[] = $probe($form, 'late');

	return $seen;
}
