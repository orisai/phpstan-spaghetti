<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Seam\Effects\Legacy;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeVisitor;
use PhpParser\NodeVisitorAbstract;
use function count;
use function in_array;
use function is_string;
use function spl_object_id;
use function strtolower;

// The variables the top level of a file writes (the targets of writes and by-reference bindings) and those it may write:
// besides, every argument of a call, which may be passed by reference; all of them where the file writes by name.
final class WrittenVariablesVisitor extends NodeVisitorAbstract
{

	/** @var array<string, true> */
	public array $names = [];

	/** @var array<string, true> */
	public array $arguments = [];

	/** @var array<string, true> */
	public array $unset = [];

	/** @var array<string, array<int, true>> the lines of the targets */
	public array $lines = [];

	/** @var array<int, true> */
	public array $includeLines = [];

	public bool $all = false;

	/** @var array<string, bool> */
	public array $firstMentions = [];

	/** @var array<int, true> */
	private array $targets = [];

	private NodeFinder $finder;

	public function __construct()
	{
		$this->finder = new NodeFinder();
	}

	public function enterNode(Node $node): ?int
	{
		if ($node instanceof Expr\Closure) {
			foreach ($node->uses as $use) {
				if ($use->byRef) {
					$this->collect($use->var);
				}
			}

			return NodeVisitor::DONT_TRAVERSE_CHILDREN;
		}

		if ($node instanceof Node\FunctionLike || $node instanceof Stmt\ClassLike) {
			return NodeVisitor::DONT_TRAVERSE_CHILDREN;
		}

		if ($node instanceof Expr\Variable && is_string($node->name) && !isset($this->firstMentions[$node->name])) {
			$this->firstMentions[$node->name] = !isset($this->targets[spl_object_id($node)]);
		}

		if ($node instanceof Expr\Assign) {
			$this->markTarget($node->var);
			$this->collect($node->var);
		} elseif ($node instanceof Expr\AssignOp) {
			$this->collect($node->var);
		} elseif ($node instanceof Expr\AssignRef) {
			$this->markTarget($node->var);
			$this->collect($node->var);
			$this->collect($node->expr);
		} elseif (
			$node instanceof Expr\PreInc
			|| $node instanceof Expr\PreDec
			|| $node instanceof Expr\PostInc
			|| $node instanceof Expr\PostDec
		) {
			$this->collect($node->var);
		} elseif ($node instanceof Stmt\Unset_) {
			foreach ($node->vars as $var) {
				$this->collect($var);
				if ($var instanceof Expr\Variable && is_string($var->name)) {
					$this->unset[$var->name] = true;
				}
			}
		} elseif ($node instanceof Stmt\Foreach_) {
			$this->markTarget($node->valueVar);
			$this->collect($node->valueVar);
			if ($node->keyVar !== null) {
				$this->markTarget($node->keyVar);
				$this->collect($node->keyVar);
			}
		} elseif ($node instanceof Stmt\Catch_) {
			if ($node->var !== null) {
				$this->markTarget($node->var);
				$this->collect($node->var);
			}
		} elseif ($node instanceof Node\StaticVar) {
			$this->markTarget($node->var);
			$this->collect($node->var);
		} elseif ($node instanceof Stmt\Global_) {
			foreach ($node->vars as $var) {
				$this->markTarget($var);
				$this->collect($var);
			}
		} elseif ($node instanceof Node\ArrayItem && $node->byRef) {
			$this->collect($node->value);
		} elseif ($node instanceof Expr\CallLike) {
			$this->call($node);
		} elseif ($node instanceof Expr\Eval_) {
			$this->all = true;
		} elseif ($node instanceof Expr\Include_) {
			$this->includeLines[$node->getStartLine()] = true;
		}

		return null;
	}

	private function call(Expr\CallLike $call): void
	{
		if ($call->isFirstClassCallable()) {
			return;
		}

		if ($call instanceof Expr\FuncCall && $call->name instanceof Node\Name) {
			$function = strtolower($call->name->getLast());
			if (
				$function === 'extract'
				|| (in_array($function, ['parse_str', 'mb_parse_str'], true) && count($call->getArgs()) < 2)
			) {
				$this->all = true;

				return;
			}
		}

		foreach ($call->getArgs() as $arg) {
			if (!$arg->value instanceof Expr\Array_ && !$arg->value instanceof Expr\List_) {
				$this->collect($arg->value, true);
			}
		}
	}

	/**
	 * @return array<string, true>
	 */
	public function readFirst(): array
	{
		$names = [];
		foreach ($this->firstMentions as $name => $read) {
			if ($read) {
				$names[$name] = true;
			}
		}

		return $names;
	}

	/**
	 * @return array<string, true>|null
	 */
	public function mayWrite(): ?array
	{
		return $this->all ? null : $this->names + $this->arguments;
	}

	private function collect(Expr $target, bool $argument = false): void
	{
		$root = $target;
		while (
			$root instanceof Expr\ArrayDimFetch
			|| $root instanceof Expr\PropertyFetch
			|| $root instanceof Expr\NullsafePropertyFetch
		) {
			if (
				$root instanceof Expr\ArrayDimFetch
				&& $root->var instanceof Expr\Variable
				&& $root->var->name === 'GLOBALS'
			) {
				if ($root->dim instanceof Node\Scalar\String_) {
					$this->add($root->dim->value, $argument, $root->getStartLine());
				} else {
					$this->all = true;
				}

				return;
			}

			$root = $root->var;
		}

		if ($root instanceof Expr\Variable) {
			if (is_string($root->name)) {
				$this->add($root->name, $argument, $root->getStartLine());
			} else {
				$this->all = true;
			}

			return;
		}

		if (!$root instanceof Expr\List_ && !$root instanceof Expr\Array_) {
			return;
		}

		foreach ($this->finder->findInstanceOf([$root], Expr\Variable::class) as $variable) {
			if (is_string($variable->name)) {
				$this->add($variable->name, false, $variable->getStartLine());
			} else {
				$this->all = true;
			}
		}
	}

	private function markTarget(Expr $target): void
	{
		if ($target instanceof Expr\Variable) {
			$this->targets[spl_object_id($target)] = true;
		} elseif ($target instanceof Expr\List_ || $target instanceof Expr\Array_) {
			foreach ($target->items as $item) {
				if ($item !== null) {
					$this->markTarget($item->value);
				}
			}
		}
	}

	private function add(string $name, bool $argument, int $line): void
	{
		if ($argument) {
			$this->arguments[$name] = true;
		} else {
			$this->names[$name] = true;
			$this->lines[$name][$line] = true;
		}
	}

}
