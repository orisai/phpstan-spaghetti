<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Includes;

use OriPhpstan\Spaghetti\Seam\EditedFile;
use OriPhpstan\Spaghetti\Seam\Effects\FileVariables;
use PhpParser\Node\Stmt;
use PHPStan\File\CouldNotReadFileException;
use PHPStan\Parser\Parser;
use PHPStan\Parser\ParserErrorsException;
use function file_get_contents;
use function sha1_file;

/**
 * One rich parse of each file per build, shared by the constant table, the include graph and the walks.
 */
final class SourceFiles
{

	private Parser $parser;

	/** @var array<string, array<Stmt>> */
	private array $asts = [];

	/** @var array<string, true> the files that do not parse */
	private array $invalid = [];

	private int $parses = 0;

	private EditedFile $editedFile;

	public function __construct(Parser $parser, EditedFile $editedFile)
	{
		$this->editedFile = $editedFile;
		$this->parser = $parser;
	}

	/**
	 * @return array<Stmt>
	 */
	public function parse(string $file): array
	{
		if (!isset($this->asts[$file])) {
			$this->parses++;
			try {
				$this->asts[$file] = $this->parser->parseFile($this->editedFile->toAnalysed($file));
				unset($this->invalid[$file]);
			} catch (ParserErrorsException | CouldNotReadFileException $e) {
				$this->asts[$file] = [];
				$this->invalid[$file] = true;
			}
		}

		return $this->asts[$file];
	}

	/**
	 * The content the file is analysed with.
	 *
	 * @return string|false false where it cannot be read
	 */
	public function read(string $file)
	{
		return @file_get_contents($this->editedFile->toAnalysed($file));
	}

	/** The file holding the content the file is analysed with. */
	public function toAnalysed(string $file): string
	{
		return $this->editedFile->toAnalysed($file);
	}

	/** The hash of the content the file is analysed with, '' where it cannot be read. */
	public function hashOf(string $file): string
	{
		return (string) @sha1_file($this->editedFile->toAnalysed($file));
	}

	/** What a kept answer depending on the file is kept under (EditedFile::identityOf()). */
	public function identityOf(string $file): string
	{
		return $this->editedFile->identityOf($file);
	}

	/** Whether the file parses, known from the last parse(). */
	public function isValid(string $file): bool
	{
		return !isset($this->invalid[$file]);
	}

	public function getParseCount(): int
	{
		return $this->parses;
	}

	/** Drops the parse of the file, which no walk of the build reads. */
	public function forget(string $file): void
	{
		if (isset($this->asts[$file])) {
			FileVariables::forget($this->asts[$file]);
			unset($this->asts[$file]);
		}
	}

	public function release(): void
	{
		foreach ($this->asts as $stmts) {
			FileVariables::forget($stmts);
		}

		$this->asts = [];
		$this->invalid = [];
		$this->parses = 0;
	}

}
