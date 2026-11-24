<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Summary\Fixtures\Zoo\Model;

/**
 * @template T of Facade
 */
final class Box
{

	public const LIMIT = 3;

	/** @var T */
	public $item;

	/**
	 * @return $this
	 */
	public function self()
	{
		return $this;
	}

	/**
	 * @return static
	 */
	public static function create()
	{
		return new static();
	}

}
