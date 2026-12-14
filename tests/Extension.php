<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti;

use OriPhpstan\Trace\Facts\ScopeFeed;
use ReflectionClass;
use function array_values;
use function dirname;

/**
 * The configuration a test container loads: the package's extension and, as PHPStan's extension installer includes it
 * in an analysis, the tracing core's.
 */
final class Extension
{

	public const File = __DIR__ . '/../extension.neon';

	/**
	 * @return list<string>
	 */
	public static function configs(string ...$more): array
	{
		return array_values([self::File, self::core(), ...$more]);
	}

	public static function core(): string
	{
		return dirname((string) (new ReflectionClass(ScopeFeed::class))->getFileName(), 3) . '/extension.neon';
	}

}
