<?php declare(strict_types = 1);

namespace Combined\Forms;

interface FormControlFactory
{

	public function create(): FormControl;

}
