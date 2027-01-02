<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Includes;

use OriPhpstan\Spaghetti\Seam\FilePaths;
use function strpos;
use function strtr;
use const DIRECTORY_SEPARATOR;

/**
 * The files PHP looks for when it includes a path, in its order.
 */
final class PathCandidates
{

	private function __construct()
	{
	}

	/**
	 * @param string $directory of the including file
	 * @param list<string> $includePath
	 * @return list<string>
	 */
	public static function of(
		string $path,
		string $directory,
		string $workingDirectory,
		array $includePath,
		string $separator = DIRECTORY_SEPARATOR
	): array
	{
		if ($path === '') {
			return [];
		}

		if ($separator === '/' && strpos($path, '\\') !== false) {
			// A backslash is a part of the name there, which a normalized path would lose.
			return $path[0] === '/' ? [$path] : [$workingDirectory . '/' . $path, $directory . '/' . $path];
		}

		$slashed = strtr($path, $separator, '/');
		if (FilePaths::isAbsolute($path) || strpos($slashed, './') === 0 || strpos($slashed, '../') === 0) {
			return [FilePaths::absolute($workingDirectory, $path, $separator)];
		}

		$candidates = [];
		foreach ([...$includePath, $directory, $workingDirectory] as $from) {
			$candidates[] = FilePaths::absolute(FilePaths::absolute($workingDirectory, $from), $path, $separator);
		}

		return $candidates;
	}

}
