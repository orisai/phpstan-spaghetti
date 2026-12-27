<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Summary;

use OriPhpstan\Spaghetti\Seam\ProjectCode;
use PHPStan\File\FileExcluder;
use PHPStan\File\FileFinder;
use function array_diff;
use function array_merge;
use function array_unique;
use function array_values;
use function sort;

/**
 * The files whose includes are followed: those of the configured paths and of the paths given on the command line.
 */
final class FileUniverse
{

	private FileFinder $fileFinder;

	private FileExcluder $fileExcluder;

	private GivenPaths $givenPaths;

	/** @var list<string> */
	private array $configured;

	/** @var list<string> */
	private array $given;

	/** @var list<string>|null */
	private ?array $paths = null;

	/** @var list<string>|null */
	private ?array $files = null;

	/**
	 * @param list<string> $paths
	 * @param list<string> $analysedPaths
	 */
	public function __construct(
		FileFinder $fileFinder,
		FileExcluder $fileExcluder,
		GivenPaths $givenPaths,
		array $paths,
		array $analysedPaths
	)
	{
		$this->fileExcluder = $fileExcluder;
		$this->fileFinder = $fileFinder;
		$this->givenPaths = $givenPaths;
		$this->configured = array_values(array_unique($paths));
		$this->given = array_values(array_unique($analysedPaths));
	}

	/**
	 * @return list<string> without the given paths that change nothing, so that such a run shares the summaries of the
	 *     configured paths
	 */
	public function getPaths(): array
	{
		return $this->paths ??= $this->selectPaths();
	}

	/**
	 * @return list<string>
	 */
	public function getFiles(): array
	{
		return $this->files ??= $this->find($this->getPaths());
	}

	/**
	 * Whether a file of the paths is none of the files only because of `excludePaths`.
	 */
	public function isExcluded(string $file): bool
	{
		return $this->fileExcluder->isExcludedFromAnalysing($file)
			&& ProjectCode::contains([...$this->configured, ...$this->given], $file);
	}

	/**
	 * @return list<string>
	 */
	private function selectPaths(): array
	{
		if ($this->configured === [] || $this->given === $this->configured) {
			return $this->given;
		}

		$files = $this->find($this->configured);
		$covered = $this->given === [] || array_diff($this->find($this->given), $files) === [];
		$paths = $covered && !$this->givenPaths->changeSymbols($this->given, $this->configured)
			? $this->configured
			: array_values(array_unique(array_merge($this->configured, $this->given)));
		if ($paths === $this->configured) {
			$this->files = $files;
		}

		return $paths;
	}

	/**
	 * @param list<string> $paths
	 * @return list<string>
	 */
	private function find(array $paths): array
	{
		$files = $paths === [] ? [] : $this->fileFinder->findFiles($paths)->getFiles();
		sort($files);

		return $files;
	}

}
