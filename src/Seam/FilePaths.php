<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Seam;

use OriPhpstan\Trace\Support\FilePaths as TraceFilePaths;
use const DIRECTORY_SEPARATOR;

/**
 * Paths compared and named alike on every operating system.
 */
final class FilePaths
{

	private function __construct()
	{
	}

	/**
	 * @return string with slashes and without `.` and `..`
	 */
	public static function normalized(string $path): string
	{
		return TraceFilePaths::normalized($path);
	}

	public static function isAbsolute(string $path): bool
	{
		return TraceFilePaths::isAbsolute($path);
	}

	/**
	 * @return string as PHPStan names the files it analyses
	 */
	public static function absolute(string $directory, string $path, string $separator = DIRECTORY_SEPARATOR): string
	{
		return TraceFilePaths::absolute($directory, $path, $separator);
	}

	/**
	 * @return string with slashes: relative to the directory for a file in it, else the normalized path
	 */
	public static function relative(string $directory, string $file): string
	{
		return TraceFilePaths::relative($directory, $file);
	}

	/**
	 * @param array<string, string> $directories normalized paths
	 * @param string $file a normalized path
	 */
	public static function isInOneOf(array $directories, string $file): bool
	{
		return TraceFilePaths::innermost($directories, $file) !== null;
	}

}
