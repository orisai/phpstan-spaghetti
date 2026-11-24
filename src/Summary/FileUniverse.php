<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Summary;

use PHPStan\File\FileFinder;
use function array_merge;
use function array_unique;
use function array_values;
use function sort;

final class FileUniverse
{

	private FileFinder $fileFinder;

	/** @var list<string> */
	private array $paths;

	/** @var list<string>|null */
	private ?array $files = null;

	/**
	 * @param list<string> $paths
	 * @param list<string> $analysedPaths
	 */
	public function __construct(FileFinder $fileFinder, array $paths, array $analysedPaths)
	{
		$this->fileFinder = $fileFinder;
		$this->paths = array_values(array_unique(array_merge($paths, $analysedPaths)));
	}

	/**
	 * @return list<string>
	 */
	public function getPaths(): array
	{
		return $this->paths;
	}

	/**
	 * @return list<string>
	 */
	public function getFiles(): array
	{
		if ($this->files === null) {
			$files = $this->paths === [] ? [] : $this->fileFinder->findFiles($this->paths)->getFiles();
			sort($files);
			$this->files = $files;
		}

		return $this->files;
	}

}
