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
	private array $configured;

	/** @var list<string> */
	private array $analysed;

	/** @var list<string>|null */
	private ?array $paths = null;

	/** @var list<string>|null */
	private ?array $files = null;

	/**
	 * @param list<string> $paths
	 * @param list<string> $analysedPaths
	 */
	public function __construct(FileFinder $fileFinder, array $paths, array $analysedPaths)
	{
		$this->fileFinder = $fileFinder;
		$this->configured = array_values(array_unique($paths));
		$this->analysed = $analysedPaths;
	}

	/**
	 * The roots of the files: the configured paths alone where the analysed ones add no file.
	 *
	 * @return list<string>
	 */
	public function getPaths(): array
	{
		if ($this->paths === null) {
			$this->find();
		}

		return $this->paths;
	}

	/**
	 * @return list<string>
	 */
	public function getFiles(): array
	{
		if ($this->files === null) {
			$this->find();
		}

		return $this->files;
	}

	/**
	 * @phpstan-assert list<string> $this->paths
	 * @phpstan-assert list<string> $this->files
	 */
	private function find(): void
	{
		$files = $this->filesOf($this->configured);
		$paths = array_values(array_unique(array_merge($this->configured, $this->analysed)));
		if ($paths !== $this->configured) {
			$all = $this->filesOf($paths);
			if ($all === $files) {
				$paths = $this->configured;
			}

			$files = $all;
		}

		$this->paths = $paths;
		$this->files = $files;
	}

	/**
	 * @param list<string> $paths
	 * @return list<string>
	 */
	private function filesOf(array $paths): array
	{
		$files = $paths === [] ? [] : $this->fileFinder->findFiles($paths)->getFiles();
		sort($files);

		return $files;
	}

}
