<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Seam;

use OriPhpstan\Trace\Support\ComputedOnce;

/**
 * Walks computed under the lock of their key: the process waits meanwhile for no value another process computes.
 */
final class LockedWalks
{

	private ComputedOnce $once;

	public function __construct(ComputedOnce $once)
	{
		$this->once = $once;
	}

	/**
	 * @template T
	 * @param callable(): T $walk
	 * @return T
	 */
	public function run(callable $walk)
	{
		return $this->once->withoutWaiting($walk);
	}

}
