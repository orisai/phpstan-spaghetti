<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Toolkit;

use OriPhpstan\Spaghetti\Seam\Packages;
use OriPhpstan\Trace\Support\InstalledPackages;
use OriPhpstan\Trace\Support\PackageType;

final class ProjectPackages
{

	/**
	 * @param 'open'|'closed' $projectType
	 */
	public static function of(string $projectType): Packages
	{
		return new Packages(new PackageType($projectType), new InstalledPackages());
	}

}
