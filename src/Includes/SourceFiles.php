<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Includes;

use OriPhpstan\Spaghetti\Seam\Effects\FileVariables;
use OriPhpstan\Trace\Support\FileReplacement;
use PhpParser\Node\Stmt;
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

	private FileReplacement $replacement;

	public function __construct(Parser $parser, FileReplacement $replacement)
	{
		$this->replacement = $replacement;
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
				$this->asts[$file] = $this->parser->parseFile($this->replacement->toAnalysed($file));
				unset($this->invalid[$file]);
			} catch (ParserErrorsException $e) {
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
		return @file_get_contents($this->replacement->toAnalysed($file));
	}

	/** The hash of the content the file is analysed with, '' where it cannot be read. */
	public function hashOf(string $file): string
	{
		return (string) @sha1_file($this->replacement->toAnalysed($file));
	}

	/** What a kept answer depending on the file is kept under (FileReplacement::identityOf()). */
	public function identityOf(string $file): string
	{
		return $this->replacement->identityOf($file) ?? $this->hashOf($file);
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
