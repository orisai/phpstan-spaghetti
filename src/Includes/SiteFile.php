<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Includes;

use PHPStan\Analyser\Scope;

final class SiteFile
{

	/**
	 * The file of the code the scope is in: in a trait's body the trait's file, not the file of the class using it.
	 */
	public static function of(Scope $scope): string
	{
		$trait = $scope->getTraitReflection();
		$file = $trait !== null ? $trait->getFileName() : null;

		return $file ?? $scope->getFile();
	}

}
