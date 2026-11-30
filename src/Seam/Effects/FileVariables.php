<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Seam\Effects;

use OriPhpstan\Trace\Facts\VariableEffects;
use PhpParser\Node;
use PhpParser\Node\Identifier;
use PhpParser\Node\Stmt;
use PhpParser\NodeTraverser;
use ReflectionClass;
use function count;
use function dirname;
use function spl_object_id;

// The read and write sets of a file's top level: the tracing core's variable effects of the top level, computed once,
// and the residue of its statements, each read once.
final class FileVariables
{

	private VariableEffects $effects;

	/** @var list<array{Stmt|null, Residue}> */
	private array $parts;

	/** @var array<int, int> */
	private array $indexes;

	/**
	 * @param list<array{Stmt|null, Residue}> $parts
	 * @param array<int, int> $indexes
	 */
	private function __construct(VariableEffects $effects, array $parts, array $indexes)
	{
		$this->effects = $effects;
		$this->parts = $parts;
		$this->indexes = $indexes;
	}

	/**
	 * @param array<Node> $nodes
	 */
	public static function of(array $nodes): self
	{
		$stmts = [];
		foreach ($nodes as $node) {
			if ($node instanceof Stmt) {
				$stmts[] = $node;
			}
		}

		$parts = [];
		$indexes = [];
		foreach ($stmts as $stmt) {
			if ($stmt instanceof Stmt\Namespace_) {
				$residue = new Residue();
				$residue->enterNamespace($stmt);
				$parts[] = [null, $residue];
				foreach ($stmt->stmts as $inner) {
					$indexes[spl_object_id($inner)] = count($parts);
					$parts[] = [$inner, self::residue($inner)];
				}

				continue;
			}

			$indexes[spl_object_id($stmt)] = count($parts);
			$parts[] = [$stmt, self::residue($stmt)];
		}

		return new self(
			VariableEffects::of(new Stmt\Function_(new Identifier('{main}'), ['stmts' => $stmts])),
			$parts,
			$indexes,
		);
	}

	// The directory of the tracing core's code the selections read, which salts what is stored from them.
	public static function effectsCode(): string
	{
		return dirname((string) (new ReflectionClass(VariableEffects::class))->getFileName());
	}

	public function written(): WrittenVariables
	{
		return Selection::writtenAsPerFileFacts($this->effects, $this->parts);
	}

	// The write set of one statement of the top level (of a namespace's statements, one of them).
	public function writtenIn(Stmt $stmt): WrittenVariables
	{
		$index = $this->indexes[spl_object_id($stmt)] ?? null;

		return Selection::writtenAsPerFileFacts($this->effects, $index !== null ? [$this->parts[$index]] : []);
	}

	public function read(): ReadVariables
	{
		return Selection::readAsPerFileFacts($this->effects, $this->parts);
	}

	private static function residue(Stmt $stmt): Residue
	{
		$residue = new Residue();
		(new NodeTraverser($residue))->traverse([$stmt]);

		return $residue;
	}

}
