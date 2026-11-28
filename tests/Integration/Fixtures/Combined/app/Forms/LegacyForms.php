<?php declare(strict_types = 1);

namespace Combined\Forms;

final class LegacyForms
{

	public static function controlFactory(): FormControlFactory
	{
		return new FormControlFactoryImpl();
	}

}
