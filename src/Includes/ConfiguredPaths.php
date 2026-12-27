<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Includes;

use function realpath;
use function strlen;
use function strncmp;
use function substr;

/**
 * The paths of the analysis as they are configured, through symlinks included, which is how PHPStan names their files.
 */
final class ConfiguredPaths
{

	/** @var array<string, string|false> the real path of each */
	private array $paths = [];

	/** @var array<string, string> */
	private array $names = [];

	/**
	 * @param list<string> $paths
	 * @param list<string> $analysedPaths
	 */
	public function __construct(array $paths, array $analysedPaths)
	{
		foreach ([...$paths, ...$analysedPaths] as $path) {
			$this->paths[$path] = realpath($path);
		}
	}

	/**
	 * @return string the file by its name under the configured paths, where it is in one of them by its real path only
	 */
	public function nameOf(string $file): string
	{
		return $this->names[$file] ??= $this->find($file);
	}

	private function find(string $file): string
	{
		foreach ($this->paths as $path => $real) {
			if (self::isIn($file, $path)) {
				return $file;
			}
		}

		$realFile = realpath($file);
		foreach ($this->paths as $path => $real) {
			if ($realFile !== false && $real !== false && self::isIn($realFile, $real)) {
				return $path . substr($realFile, strlen($real));
			}
		}

		return $file;
	}

	private static function isIn(string $file, string $path): bool
	{
		return $file === $path || strncmp($file, $path . '/', strlen($path) + 1) === 0;
	}

}
