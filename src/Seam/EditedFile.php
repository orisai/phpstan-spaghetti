<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Seam;

use OriPhpstan\Trace\Support\FileReplacement;
use function is_file;
use function sha1_file;

/** The file PHPStan's editor mode analyses a temporary copy of, through the tracing core's replacement. */
final class EditedFile
{

	private FileReplacement $replacement;

	public function __construct(FileReplacement $replacement)
	{
		$this->replacement = $replacement;
	}

	/** Whether the content of a file of the project is another one than the saved one. */
	public function isChanged(): bool
	{
		return $this->replacement->isChanged();
	}

	/** The project's name of a file. */
	public function toProject(string $file): string
	{
		return $this->replacement->toProject($file);
	}

	/** The file holding the content a file of the project is analysed with. */
	public function toAnalysed(string $file): string
	{
		return $this->replacement->toAnalysed($file);
	}

	/** What a kept answer reading the file is found by: the hash of its content or the identity of the edited copy. */
	public function identityOf(string $file): string
	{
		return $this->replacement->identityOf($file) ?? (is_file($file) ? (string) sha1_file($file) : '');
	}

}
