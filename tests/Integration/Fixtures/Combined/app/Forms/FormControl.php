<?php declare(strict_types = 1);

namespace Combined\Forms;

use Nette\Application\UI\Control;
use Nette\Forms\Form;

final class FormControl extends Control
{

	public function createForm(): Form
	{
		$form = new Form();
		$form->addText('email');
		$form->addCheckbox('agree');
		$form->addSubmit('send');

		return $form;
	}

}
