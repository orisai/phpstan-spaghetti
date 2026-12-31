<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Seam\Effects;

use OriPhpstan\Trace\Facts\VariableEffects;
use PhpParser\Node;
use PhpParser\Node\Stmt;
use ReflectionClass;
use function count;
use function dirname;
use function spl_object_id;

/**
 * The read and write sets of a file's top level: the tracing core's variable effects of the top level, computed once
 * for the analysed PHP version, and its doc tags, calls and declarations by the statement they are in.
 */
final class FileVariables
{

	private VariableEffects $effects;

	/** @var list<FilePart> */
	private array $parts;

	/** @var array<int, int> */
	private array $indexes;

	private ?int $phpVersionId;

	/**
	 * @param list<FilePart> $parts
	 * @param array<int, int> $indexes
	 */
	private function __construct(VariableEffects $effects, array $parts, array $indexes, ?int $phpVersionId)
	{
		$this->effects = $effects;
		$this->parts = $parts;
		$this->indexes = $indexes;
		$this->phpVersionId = $phpVersionId;
	}

	/**
	 * @param array<Node> $nodes
	 * @param int|null $phpVersionId the analysed PHP version (`PHP_VERSION_ID` format)
	 */
	public static function of(array $nodes, ?int $phpVersionId = null): self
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
				$parts[] = new FilePart(null, $stmt);
				foreach ($stmt->stmts as $inner) {
					$indexes[spl_object_id($inner)] = count($parts);
					$parts[] = new FilePart($inner, $inner);
				}

				continue;
			}

			$indexes[spl_object_id($stmt)] = count($parts);
			$parts[] = new FilePart($stmt, $stmt);
		}

		$located = [];
		$byNode = [];
		foreach ($parts as $part) {
			$byNode[spl_object_id($part->node)] = $part;
			if ($part->node->getStartFilePos() >= 0) {
				$located[] = $part;
			}
		}

		$effects = VariableEffects::ofStatements($stmts, $phpVersionId);
		foreach ($effects->annotations() as $annotation) {
			$node = $annotation->getPoint()->getNode();
			$part = $byNode[spl_object_id($node)] ?? self::partAt($located, $node);
			if ($part !== null) {
				$part->annotations[] = $annotation;
			}
		}

		foreach ($effects->calls() as $call) {
			$part = self::partAt($located, $call->getNode());
			if ($part !== null) {
				$part->calls[] = $call;
			}
		}

		foreach ($effects->declarations() as $declaration) {
			$part = self::partAt($located, $declaration->getNode());
			if ($part !== null) {
				$part->declarations[] = $declaration;
			}
		}

		return new self($effects, $parts, $indexes, $phpVersionId);
	}

	/**
	 * Takes the facts kept on the statements off them, so dropping the statements frees them.
	 *
	 * @param array<Stmt> $stmts
	 */
	public static function forget(array $stmts): void
	{
		VariableEffects::forget($stmts);
	}

	/**
	 * The directory of the tracing core's code the selections read, which salts what is stored from them.
	 */
	public static function effectsCode(): string
	{
		return dirname((string) (new ReflectionClass(VariableEffects::class))->getFileName());
	}

	public function written(): WrittenVariables
	{
		return Selection::writtenAsPerFileFacts($this->effects, $this->parts);
	}

	/**
	 * The write set of one statement of the top level (of a namespace's statements, one of them).
	 */
	public function writtenIn(Stmt $stmt): WrittenVariables
	{
		$index = $this->indexes[spl_object_id($stmt)] ?? null;

		return Selection::writtenAsPerFileFacts($this->effects, $index !== null ? [$this->parts[$index]] : []);
	}

	public function read(): ReadVariables
	{
		return Selection::readAsPerFileFacts(
			$this->effects,
			$this->parts,
			$this->phpVersionId !== null && $this->phpVersionId < 80_000,
		);
	}

	/**
	 * The innermost part a node is in, of the parts in source order (not the statements this package adds).
	 *
	 * @param list<FilePart> $parts
	 */
	private static function partAt(array $parts, Node $node): ?FilePart
	{
		$position = $node->getStartFilePos();
		$low = 0;
		$high = count($parts) - 1;
		while ($low <= $high) {
			$middle = (int) (($low + $high) / 2);
			if ($parts[$middle]->node->getStartFilePos() <= $position) {
				$low = $middle + 1;
			} else {
				$high = $middle - 1;
			}
		}

		for ($index = $high; $index >= 0; $index--) {
			if ($node->getEndFilePos() <= $parts[$index]->node->getEndFilePos()) {
				return $parts[$index];
			}
		}

		return null; // @codeCoverageIgnore every node is in a located part
	}

}
