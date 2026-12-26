<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Includes;

use OriPhpstan\Spaghetti\Seam\EditedFile;
use PHPStan\Analyser\Scope;

final class SiteFile
{

	private EditedFile $editedFile;

	public function __construct(EditedFile $editedFile)
	{
		$this->editedFile = $editedFile;
	}

	/**
	 * The file of the code the scope is in, by its name in the project: in a trait's body the trait's file, not the file
	 * of the class using it.
	 */
	public function of(Scope $scope): string
	{
		$trait = $scope->getTraitReflection();
		$file = $trait !== null ? $trait->getFileName() : null;

		return $this->editedFile->toProject($file ?? $scope->getFile());
	}

}
