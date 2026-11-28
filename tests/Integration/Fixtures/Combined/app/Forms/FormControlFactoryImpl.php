<?php declare(strict_types = 1);

namespace Combined\Forms;

final class FormControlFactoryImpl implements FormControlFactory
{

	public function create(): FormControl
	{
		return new FormControl();
	}

}
