<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Seam;

use OriPhpstan\Trace\Support\InstalledPackages;
use OriPhpstan\Trace\Support\PackageType;

/**
 * Whether code outside the analysis may include the files of the project, and which package a file belongs to.
 */
final class Packages
{

	private PackageType $packageType;

	private InstalledPackages $installed;

	public function __construct(PackageType $packageType, InstalledPackages $installed)
	{
		$this->packageType = $packageType;
		$this->installed = $installed;
	}

	/**
	 * Whether the project is a library (`projectType: open`).
	 */
	public function isOpen(): bool
	{
		return $this->packageType->get() === PackageType::LIBRARY;
	}

	/**
	 * @return string|null null for a file of the project itself
	 */
	public function packageOf(string $file): ?string
	{
		return $this->installed->packageOf($file);
	}

}
