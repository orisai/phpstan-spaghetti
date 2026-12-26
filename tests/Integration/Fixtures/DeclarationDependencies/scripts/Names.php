<?php

trait Names
{

	public static function name(): string
	{
		include __DIR__ . '/named.php';

		return $named;
	}

}
