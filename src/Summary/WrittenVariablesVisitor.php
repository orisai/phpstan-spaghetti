<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Summary;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeFinder;
use PhpParser\NodeVisitor;
use PhpParser\NodeVisitorAbstract;
use function is_string;

final class WrittenVariablesVisitor extends NodeVisitorAbstract
{

	/** @var array<string, true> */
	public array $names = [];

	/** @var array<string, true> */
	public array $unset = [];

	private NodeFinder $finder;

	public function __construct()
	{
		$this->finder = new NodeFinder();
	}

	public function enterNode(Node $node): ?int
	{
		if ($node instanceof Node\FunctionLike || $node instanceof Node\Stmt\ClassLike) {
			return NodeVisitor::DONT_TRAVERSE_CHILDREN;
		}

		if ($node instanceof Expr\Assign || $node instanceof Expr\AssignRef || $node instanceof Expr\AssignOp) {
			$this->collect($node->var);
		} elseif ($node instanceof Node\Stmt\Unset_) {
			foreach ($node->vars as $var) {
				$this->collect($var);
				if ($var instanceof Expr\Variable && is_string($var->name)) {
					$this->unset[$var->name] = true;
				}
			}
		} elseif ($node instanceof Node\Stmt\Foreach_) {
			$this->collect($node->valueVar);
			if ($node->keyVar !== null) {
				$this->collect($node->keyVar);
			}
		}

		return null;
	}

	private function collect(Expr $target): void
	{
		$root = $target;
		while ($root instanceof Expr\ArrayDimFetch) {
			$root = $root->var;
		}

		if ($root instanceof Expr\Variable && is_string($root->name)) {
			$this->names[$root->name] = true;

			return;
		}

		if (!$root instanceof Expr\List_ && !$root instanceof Expr\Array_) {
			return;
		}

		foreach ($this->finder->findInstanceOf([$root], Expr\Variable::class) as $variable) {
			if (is_string($variable->name)) {
				$this->names[$variable->name] = true;
			}
		}
	}

}
