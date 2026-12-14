<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Toolkit;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use function bin2hex;
use function dirname;
use function getmypid;
use function is_dir;
use function is_file;
use function is_link;
use function mkdir;
use function random_bytes;
use function realpath;
use function register_shutdown_function;
use function rmdir;
use function sprintf;
use function strlen;
use function strpos;
use function substr;
use function sys_get_temp_dir;
use function unlink;

/**
 * Unique scratch paths of a test process, removed when the process that asked for them ends.
 */
final class TempDirectory
{

	public const DIRECTORY = 'orisai-phpstan-spaghetti-tests';

	/** @var list<string> */
	private static array $paths = [];

	private static ?int $process = null;

	/**
	 * @return string a path that does not exist yet, under the system temp directory
	 */
	public static function path(string $prefix, string $suffix = ''): string
	{
		return self::register(sys_get_temp_dir() . '/' . self::DIRECTORY, $prefix, $suffix);
	}

	/**
	 * @return string a path that does not exist yet, under the project root
	 */
	public static function inProject(string $prefix, string $suffix = ''): string
	{
		$projectRoot = dirname(__DIR__, 2);
		$realRoot = (string) realpath($projectRoot);
		$temp = (string) realpath(sys_get_temp_dir());
		$parent = strpos($temp, $realRoot . '/') === 0
			? $projectRoot . substr($temp, strlen($realRoot)) . '/' . self::DIRECTORY
			: $projectRoot . '/var/tmp/' . self::DIRECTORY;

		return self::register($parent, $prefix, $suffix);
	}

	private static function register(string $parent, string $prefix, string $suffix): string
	{
		$pid = (int) getmypid();
		if (self::$process !== $pid) {
			self::$process = $pid;
			self::$paths = [];
			register_shutdown_function(static function () use ($pid): void {
				if (getmypid() === $pid) {
					self::removeAll();
				}
			});
		}

		if (!is_dir($parent) && !@mkdir($parent, 0777, true) && !is_dir($parent)) {
			throw new RuntimeException(sprintf('Unable to create the directory "%s".', $parent));
		}

		$path = $parent . '/' . $prefix . '-' . $pid . '-' . bin2hex(random_bytes(6)) . $suffix;
		self::$paths[] = $path;

		return $path;
	}

	private static function removeAll(): void
	{
		foreach (self::$paths as $path) {
			self::delete($path);
		}

		self::$paths = [];
	}

	private static function delete(string $path): void
	{
		if (is_file($path) || is_link($path)) {
			@unlink($path);

			return;
		}

		if (!is_dir($path)) {
			return;
		}

		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
			RecursiveIteratorIterator::CHILD_FIRST,
		);
		foreach ($iterator as $item) {
			if ($item instanceof SplFileInfo) {
				$item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
			}
		}

		@rmdir($path);
	}

}
