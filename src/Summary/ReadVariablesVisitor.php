<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Summary;

use PhpParser\Comment\Doc;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeVisitor;
use PhpParser\NodeVisitorAbstract;
use function count;
use function in_array;
use function is_string;
use function preg_match_all;
use function strtolower;

// The variables the top level of a file may read: every name it mentions, all of them for what reads by name.
final class ReadVariablesVisitor extends NodeVisitorAbstract
{

	private const ReadingAll = ['extract', 'compact', 'get_defined_vars', 'eval', 'parse_str'];

	/** @var array<string, true> */
	public array $names = [];

	public bool $all = false;

	public function enterNode(Node $node): ?int
	{
		foreach ($node->getComments() as $comment) {
			if (
				$comment instanceof Doc
				&& preg_match_all(
					'~@(?:phpstan-|psalm-)?var\s[^\n]*?\$(\w+)~',
					$comment->getText(),
					$matches,
				) > 0
			) {
				foreach ($matches[1] as $name) {
					$this->names[$name] = true;
				}
			}
		}

		if ($node instanceof Expr\Closure) {
			foreach ($node->uses as $use) {
				if (is_string($use->var->name)) {
					$this->names[$use->var->name] = true;
				}
			}

			return NodeVisitor::DONT_TRAVERSE_CHILDREN;
		}

		if ($node instanceof Node\Stmt\Function_ || $node instanceof Node\Stmt\ClassLike) {
			return NodeVisitor::DONT_TRAVERSE_CHILDREN;
		}

		if ($node instanceof Expr\Variable) {
			if (!is_string($node->name) || $node->name === 'GLOBALS') {
				$this->all = true;
			} else {
				$this->names[$node->name] = true;
			}
		} elseif ($node instanceof Expr\Eval_) {
			$this->all = true;
		} elseif ($node instanceof Expr\FuncCall && $node->name instanceof Node\Name) {
			$function = strtolower($node->name->getLast());
			if (
				in_array($function, self::ReadingAll, true)
				&& ($function !== 'parse_str' || count($node->args) < 2)
			) {
				$this->all = true;
			}
		} elseif ($node instanceof Expr\FuncCall) {
			$this->all = true;
		}

		return null;
	}

}
