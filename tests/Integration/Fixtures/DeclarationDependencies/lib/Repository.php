<?php

class Repository
{

	use Names;

	public const LIMIT = 10;

	/** @var int */
	public $count = 0;

	/** @return list<string> */
	public function rows(): array
	{
		return ['a'];
	}

}
