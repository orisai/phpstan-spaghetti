<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Summary;

use PHPStan\Dependency\Dependencies;
use PHPStan\Dependency\DependencyResolver;
use function array_fill_keys;
use function is_array;
use function is_string;
use function ksort;
use function sha1_file;
use const SORT_STRING;

/**
 * @phpstan-type Recorded array{files: array<string, string>, packages: array<string, string>}
 */
final class WalkDependencies
{

	private DependencyResolver $resolver;

	/** @var array<string, true> */
	private array $analysedFiles = [];

	/** @var array<string, string> */
	private array $hashes = [];

	private InstalledPackages $packages;

	public function __construct(DependencyResolver $resolver, InstalledPackages $packages)
	{
		$this->resolver = $resolver;
		$this->packages = $packages;
	}

	/**
	 * @param list<string> $files
	 */
	public function reset(array $files): void
	{
		$this->analysedFiles = array_fill_keys($files, true);
		$this->hashes = [];
	}

	/**
	 * @return Recorded
	 */
	public function resolve(?Dependencies $dependencies): array
	{
		$resolved = $this->resolver->resolveFileDependencies($dependencies, $this->analysedFiles);
		$files = [];
		foreach ($resolved->fileDependencies as $file) {
			$files[$file] = $this->hashOf($file);
		}

		$packages = [];
		foreach ($resolved->packageDependencies as $package) {
			$packages[$package] = $this->packages->versionOf($package);
		}

		ksort($files, SORT_STRING);
		ksort($packages, SORT_STRING);

		return ['files' => $files, 'packages' => $packages];
	}

	/**
	 * @param mixed $recorded
	 */
	public function unchanged($recorded): bool
	{
		if (!is_array($recorded) || !is_array($recorded['files'] ?? null) || !is_array($recorded['packages'] ?? null)) {
			return false; // @codeCoverageIgnore malformed dependencies in a cache file
		}

		foreach ($recorded['files'] as $file => $hash) {
			if (!is_string($file) || $this->hashOf($file) !== $hash) {
				return false;
			}
		}

		foreach ($recorded['packages'] as $package => $version) {
			if (!is_string($package) || $this->packages->versionOf($package) !== $version) {
				return false;
			}
		}

		return true;
	}

	/**
	 * @param list<Recorded> $all
	 * @return Recorded
	 */
	public static function union(array $all): array
	{
		$union = ['files' => [], 'packages' => []];
		foreach ($all as $recorded) {
			$union['files'] += $recorded['files'];
			$union['packages'] += $recorded['packages'];
		}

		ksort($union['files'], SORT_STRING);
		ksort($union['packages'], SORT_STRING);

		return $union;
	}

	private function hashOf(string $file): string
	{
		return $this->hashes[$file] ??= (string) @sha1_file($file);
	}

}
