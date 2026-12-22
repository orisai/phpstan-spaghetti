<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Seam;

use OriPhpstan\Trace\Support\RecordedDependencies;
use PHPStan\Dependency\Dependencies;

/**
 * The files and packages a walk depended on, through the tracing core's record of them.
 *
 * @phpstan-type Recorded array{files: array<string, string>, packages: array<string, string>}
 */
final class WalkDependencies
{

	private RecordedDependencies $dependencies;

	public function __construct(RecordedDependencies $dependencies)
	{
		$this->dependencies = $dependencies;
	}

	/**
	 * @param list<string> $files the files of the build, hashed again from now on
	 */
	public function reset(array $files): void
	{
		$this->dependencies->reset($files);
	}

	/**
	 * @return Recorded
	 */
	public function resolve(?Dependencies $dependencies): array
	{
		return $this->dependencies->resolve($dependencies);
	}

	/**
	 * @param mixed $recorded
	 */
	public function unchanged($recorded): bool
	{
		return $this->dependencies->unchanged($recorded);
	}

	/**
	 * @param list<Recorded> $all
	 * @return Recorded
	 */
	public static function union(array $all): array
	{
		return RecordedDependencies::union($all);
	}

}
