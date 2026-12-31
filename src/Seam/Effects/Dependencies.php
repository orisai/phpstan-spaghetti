<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Seam\Effects;

use Closure;
use OriPhpstan\Spaghetti\Seam\SentText;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\ResultCache\ResultCacheValueExtension;
use PHPStan\Analyser\Scope;
use function explode;

/**
 * What an answer about called functions rests on, each a string: a file, or a value a result cache extension gives.
 */
final class Dependencies
{

	private const Value = "\0";

	/**
	 * @param class-string<ResultCacheValueExtension> $extension
	 * @param string $key as the extension names it, encoded
	 */
	public static function value(string $extension, string $key): string
	{
		return self::Value . $extension . self::Value . $key;
	}

	/**
	 * @param Scope&DependencyTracker $scope
	 * @return Closure(string): void tracks what it is given on the scope
	 */
	public static function tracked(Scope $scope): Closure
	{
		return static function (string $dependency) use ($scope): void {
			if ($dependency[0] !== self::Value) {
				$scope->trackFileDependency($dependency);

				return;
			}

			/** @var class-string<ResultCacheValueExtension> $extension */
			[, $extension, $key] = explode(self::Value, $dependency, 3);
			$scope->trackValueDependency($extension, SentText::encode(SentText::decode($key)));
		};
	}

}
