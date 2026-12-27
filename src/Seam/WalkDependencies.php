<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Seam;

use OriPhpstan\Trace\Support\RecordedDependencies;
use PHPStan\Dependency\Dependencies;
use ReflectionClass;
use function dirname;

/**
 * The files, packages and absent symbols a walk depended on, through the tracing core's record of them.
 *
 * @phpstan-type Recorded array{files: array<string, string>, packages: array<string, string>, absent: list<string>}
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
	 * Runs the walk and records what it depended on.
	 *
	 * @template T
	 * @param callable(): array{T, Dependencies|null} $walk
	 * @return array{T, Recorded}
	 */
	public function record(string $file, callable $walk): array
	{
		return $this->dependencies->record($walk, $file);
	}

	/**
	 * @param mixed $recorded
	 */
	public function unchanged($recorded): bool
	{
		return $this->dependencies->unchanged($recorded);
	}

	/**
	 * The directory of the tracing core's code that makes what a dependency is compared by.
	 */
	public static function digestsCode(): string
	{
		return dirname((string) (new ReflectionClass(RecordedDependencies::class))->getFileName());
	}

	/**
	 * The files compared by their whole content.
	 *
	 * @param array<string, string> $hashes
	 * @return Recorded
	 */
	public static function ofFiles(array $hashes): array
	{
		return ['files' => $hashes, 'packages' => [], 'absent' => []];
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
