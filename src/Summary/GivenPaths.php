<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Summary;

use PHPStan\Reflection\BetterReflection\SourceLocator\OptimizedDirectorySourceLocatorRepository;
use PHPStan\Reflection\BetterReflection\SourceLocator\OptimizedSingleFileSourceLocatorRepository;
use function array_keys;
use function array_merge;
use function array_slice;
use function count;
use function in_array;
use function is_file;

/**
 * Whether PHPStan finds another declaration of a symbol with the paths given on the command line than without them.
 *
 * @phpstan-type Symbols array{array<string, list<string>>, array<string, list<string>>, array<string, list<string>>}
 */
final class GivenPaths
{

	private const Functions = 1;

	private const Kinds = ['classes', 'functions', 'constants'];

	private OptimizedSingleFileSourceLocatorRepository $files;

	private OptimizedDirectorySourceLocatorRepository $directories;

	/** @var list<string> */
	private array $scanFiles;

	/**
	 * @param list<string> $scanFiles
	 */
	public function __construct(
		OptimizedSingleFileSourceLocatorRepository $files,
		OptimizedDirectorySourceLocatorRepository $directories,
		array $scanFiles
	)
	{
		$this->files = $files;
		$this->directories = $directories;
		$this->scanFiles = $scanFiles;
	}

	/**
	 * @param list<string> $given paths whose files are all among those of the configured ones
	 * @param list<string> $configured
	 */
	public function changeSymbols(array $given, array $configured): bool
	{
		// PHPStan asks the given paths first, in their order.
		if ($given === array_slice($configured, 0, count($given))) {
			return false;
		}

		$known = [];
		foreach (array_merge($configured, $this->scanFiles) as $path) {
			$known[] = $this->symbolsOf($path);
		}

		foreach ($given as $path) {
			if (!$this->foundAlike($this->symbolsOf($path), $known)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param Symbols $symbols
	 * @param list<Symbols> $known
	 */
	private function foundAlike(array $symbols, array $known): bool
	{
		foreach ($symbols as $kind => $filesByName) {
			foreach ($filesByName as $name => $files) {
				$others = [];
				foreach ($known as $knownSymbols) {
					foreach ($knownSymbols[$kind][$name] ?? [] as $file) {
						$others[$file] = true;
					}
				}

				$others = array_keys($others);
				if ($others === $files && count($files) === 1) {
					continue;
				}

				// Methods are among the functions of a directory.
				if ($kind !== self::Functions || !$this->declaredOnce($name, $files, $others)) {
					return false;
				}
			}
		}

		return true;
	}

	/**
	 * @param list<string> $files
	 * @param list<string> $others
	 */
	private function declaredOnce(string $function, array $files, array $others): bool
	{
		$declaring = [];
		foreach (array_merge($files, $others) as $file) {
			if (isset($this->files->getOrCreate($file)->getPresentSymbols()['functions'][$function])) {
				$declaring[$file] = true;
			}
		}

		return $declaring === [] || (count($declaring) === 1 && in_array(array_keys($declaring)[0], $others, true));
	}

	/**
	 * @return Symbols the files a symbol may be found in, by kind and name
	 */
	private function symbolsOf(string $path): array
	{
		$symbols = [[], [], []];
		if (is_file($path)) {
			$present = $this->files->getOrCreate($path)->getPresentSymbols();
			foreach (self::Kinds as $kind => $key) {
				foreach (array_keys($present[$key]) as $name) {
					$symbols[$kind][$name] = [$path];
				}
			}

			return $symbols;
		}

		/** @var array{array<string, string>, array<string, list<string>>, array<string, string>} $maps */
		$maps = $this->directories->getOrCreate($path)->getSymbolMaps();
		foreach ($maps as $kind => $filesByName) {
			foreach ($filesByName as $name => $files) {
				$symbols[$kind][$name] = (array) $files;
			}
		}

		return $symbols;
	}

}
