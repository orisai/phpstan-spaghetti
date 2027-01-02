<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Includes;

use OriPhpstan\Spaghetti\Seam\FilePaths;
use function realpath;
use function strcasecmp;
use const DIRECTORY_SEPARATOR;

/**
 * The paths of the analysis as they are configured, through symlinks included, which is how PHPStan names their files.
 */
final class ConfiguredPaths
{

	/** @var array<string, string> by the configured path */
	private array $paths = [];

	/** @var array<string, string> the real path of each that exists */
	private array $realPaths = [];

	/** @var array<string, string> */
	private array $names = [];

	/**
	 * @param list<string> $paths
	 * @param list<string> $analysedPaths
	 */
	public function __construct(array $paths, array $analysedPaths)
	{
		foreach ([...$paths, ...$analysedPaths] as $path) {
			$this->paths[$path] = FilePaths::normalized($path);
			$real = realpath($path);
			if ($real !== false) {
				$this->realPaths[$path] = FilePaths::normalized($real);
			}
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
		if (FilePaths::isInOneOf($this->paths, FilePaths::normalized($file))) {
			return $this->asStored($file);
		}

		$real = realpath($file);
		if ($real === false) {
			return $file;
		}

		$real = FilePaths::normalized($real);
		foreach ($this->realPaths as $path => $realPath) {
			if ($real === $realPath) {
				return $path;
			}

			$name = FilePaths::relative($realPath, $real);
			if (!FilePaths::isAbsolute($name)) {
				return FilePaths::absolute($path, $name);
			}
		}

		return $file;
	}

	/**
	 * Windows finds a file by its name in any case, PHPStan names it by the case it is stored in.
	 */
	private function asStored(string $file): string
	{
		$real = DIRECTORY_SEPARATOR === '\\' ? realpath($file) : false;

		return $real !== false && strcasecmp($real, $file) === 0 ? $real : $file;
	}

}
