<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Includes;

use OriPhpstan\Trace\Support\FileReplacement;
use PHPStan\Analyser\Scope;

final class SiteFile
{

	private FileReplacement $replacement;

	public function __construct(FileReplacement $replacement)
	{
		$this->replacement = $replacement;
	}

	/**
	 * The file of the code the scope is in, by its name in the project: in a trait's body the trait's file, not the file
	 * of the class using it.
	 */
	public function of(Scope $scope): string
	{
		$trait = $scope->getTraitReflection();
		$file = $trait !== null ? $trait->getFileName() : null;

		return $this->replacement->toProject($file ?? $scope->getFile());
	}

}
