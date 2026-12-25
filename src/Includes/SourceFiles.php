<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Includes;

use OriPhpstan\Spaghetti\Seam\Effects\FileVariables;
use PhpParser\Node\Stmt;
use PHPStan\Parser\Parser;
use PHPStan\Parser\ParserErrorsException;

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

	public function __construct(Parser $parser)
	{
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
				$this->asts[$file] = $this->parser->parseFile($file);
				unset($this->invalid[$file]);
			} catch (ParserErrorsException $e) {
				$this->asts[$file] = [];
				$this->invalid[$file] = true;
			}
		}

		return $this->asts[$file];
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
