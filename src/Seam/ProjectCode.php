<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Seam;

use OriPhpstan\Trace\VendorBoundary;

/**
 * The tracing core's answer which files are inside the paths, those excluded from the analysis too.
 */
final class ProjectCode
{

	/**
	 * @param list<string> $paths
	 */
	public static function contains(array $paths, string $file): bool
	{
		return VendorBoundary::ofPaths($paths)->isFirstParty($file);
	}

}
