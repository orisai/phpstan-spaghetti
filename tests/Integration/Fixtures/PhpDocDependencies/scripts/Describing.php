<?php

trait Describing
{

	/** @return int the described method */
	public function described()
	{
		/** @var int $returned */
		$returned = anything();
		include __DIR__ . '/seen.php';

		return $returned; // @phpstan-ignore return.type
	}

}
