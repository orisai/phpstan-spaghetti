<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Summary;

use Composer\Autoload\ClassLoader;
use function array_keys;
use function array_unique;
use function array_values;
use function basename;
use function class_exists;
use function file_get_contents;
use function getenv;
use function is_array;
use function is_dir;
use function is_file;
use function is_string;
use function json_decode;
use function realpath;
use function sort;
use function str_replace;
use function strpos;
use function trim;

/**
 * The vendor directories of Composer whose autoload.php an included file may be: those of the class loaders the
 * running process registered, and under each project root (PHPStan's Composer projects and the working directory)
 * the one its composer.json configures (config.vendor-dir, `vendor` by default) and COMPOSER_VENDOR_DIR.
 */
final class ComposerVendorDirectories
{

	/** @var list<string> */
	private array $roots;

	/** @var list<string>|null */
	private ?array $directories = null;

	/**
	 * @param list<string> $composerAutoloaderProjectPaths
	 */
	public function __construct(string $currentWorkingDirectory, array $composerAutoloaderProjectPaths)
	{
		$this->roots = array_values(array_unique([...$composerAutoloaderProjectPaths, $currentWorkingDirectory]));
	}

	/**
	 * @return list<string>
	 */
	public function get(): array
	{
		if ($this->directories !== null) {
			return $this->directories;
		}

		$candidates = [];
		if (class_exists(ClassLoader::class, false)) {
			foreach (array_keys(ClassLoader::getRegisteredLoaders()) as $directory) {
				$candidates[] = $directory;
			}
		}

		$environment = getenv('COMPOSER_VENDOR_DIR');
		foreach ($this->roots as $root) {
			$candidates[] = self::absolute($root, self::configured($root));
			if (is_string($environment) && $environment !== '') {
				$candidates[] = self::absolute($root, $environment);
			}
		}

		$directories = [];
		foreach ($candidates as $candidate) {
			$real = realpath($candidate);
			if ($real !== false && is_dir($real)) {
				$directories[str_replace('\\', '/', $real)] = true;
			}
		}

		$directories = array_keys($directories);
		sort($directories);

		return $this->directories = $directories;
	}

	public function isAutoloadFile(string $file): bool
	{
		if (basename($file) !== 'autoload.php') {
			return false;
		}

		$real = realpath($file);
		$file = str_replace('\\', '/', $real !== false ? $real : $file);
		foreach ($this->get() as $directory) {
			if ($file === $directory . '/autoload.php') {
				return true;
			}
		}

		return false;
	}

	// The vendor directory composer.json (or the file COMPOSER names, as Composer and PHPStan read it) configures.
	private static function configured(string $root): string
	{
		$name = getenv('COMPOSER');
		foreach ([is_string($name) && $name !== '' ? basename(trim($name)) : null, 'composer.json'] as $file) {
			if ($file === null || !is_file($root . '/' . $file)) {
				continue;
			}

			$config = json_decode((string) file_get_contents($root . '/' . $file), true);
			$directory = is_array($config) && is_array(
				$config['config'] ?? null,
			)
				? $config['config']['vendor-dir'] ?? null
				: null;

			return is_string($directory) && $directory !== '' ? $directory : 'vendor';
		}

		return 'vendor';
	}

	private static function absolute(string $root, string $path): string
	{
		return strpos($path, '/') === 0 || (isset($path[1]) && $path[1] === ':')
			? $path
			: $root . '/' . trim($path, '/');
	}

}
