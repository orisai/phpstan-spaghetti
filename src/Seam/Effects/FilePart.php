<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Seam\Effects;

use OriPhpstan\Trace\Facts\Call;
use OriPhpstan\Trace\Facts\Declaration;
use OriPhpstan\Trace\Facts\VariableEffect;
use PhpParser\Node\Stmt;

/**
 * A top-level statement of a file (a namespace's own line apart from its statements) with what the tracing core lists
 * of the file's top level inside it: the doc tags, the calls and the function-likes it declares.
 */
final class FilePart
{

	public ?Stmt $stmt;

	public Stmt $node;

	/** @var list<VariableEffect> */
	public array $annotations = [];

	/** @var list<Call> */
	public array $calls = [];

	/** @var list<Declaration> */
	public array $declarations = [];

	public function __construct(?Stmt $stmt, Stmt $node)
	{
		$this->stmt = $stmt;
		$this->node = $node;
	}

}
