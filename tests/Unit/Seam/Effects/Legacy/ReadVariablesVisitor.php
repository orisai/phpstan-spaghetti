<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Seam\Effects\Legacy;

use PhpParser\Comment\Doc;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;
use PhpParser\NodeVisitorAbstract;
use function array_pop;
use function count;
use function in_array;
use function is_string;
use function ltrim;
use function preg_match_all;
use function spl_object_id;
use function strtolower;

// Names: every variable the top level of a file mentions (all of them for what reads by name), what flows into it.
// Values: the variables whose value the file may read, at its top level or where it sees the top level (closure use,
// global, $GLOBALS in a function).
final class ReadVariablesVisitor extends NodeVisitorAbstract
{

	private const ScopeFunctions = ['extract', 'compact', 'get_defined_vars', 'parse_str', 'mb_parse_str', 'assert'];

	/** @var array<string, true> */
	public array $names = [];

	public bool $all = false;

	/** @var array<string, true> */
	public array $values = [];

	public bool $valuesAll = false;

	private int $functionDepth = 0;

	/** @var array<int, true> */
	private array $functions = [];

	/** @var list<array<string, true>> */
	private array $arrowParameters = [];

	/** @var array<int, true> */
	private array $written = [];

	public function enterNode(Node $node): ?int
	{
		if ($this->functionDepth > 0) {
			$this->enterInFunction($node);

			if ($node instanceof Node\FunctionLike || $node instanceof Stmt\ClassLike) {
				$this->openFunction($node);
			}

			return null;
		}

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
					$this->values[$use->var->name] = true;
				}
			}

			$this->openFunction($node);

			return null;
		}

		if ($node instanceof Stmt\Function_ || $node instanceof Stmt\ClassLike) {
			$this->openFunction($node);

			return null;
		}

		if ($node instanceof Expr\ArrowFunction) {
			$parameters = [];
			foreach ($node->params as $parameter) {
				if ($parameter->var instanceof Expr\Variable && is_string($parameter->var->name)) {
					$parameters[$parameter->var->name] = true;
				}
			}

			$this->arrowParameters[] = $parameters;
		}

		$this->markWritten($node);

		if ($node instanceof Expr\Variable) {
			if (!is_string($node->name) || $node->name === 'GLOBALS') {
				$this->readAll();
			} else {
				$this->names[$node->name] = true;
				if (!isset($this->written[spl_object_id($node)]) && !$this->isArrowParameter($node->name)) {
					$this->values[$node->name] = true;
				}
			}
		} elseif ($node instanceof Expr\Eval_) {
			$this->readAll();
		} elseif ($node instanceof Expr\FuncCall && $node->name instanceof Node\Name) {
			$function = strtolower($node->name->getLast());
			if ($function === 'compact') {
				$this->compact($node);
			} elseif (self::readsByName($function, $node->args) || self::callsScopeFunction($function, $node->args)) {
				$this->readAll();
			}
		}

		return null;
	}

	public function leaveNode(Node $node): ?int
	{
		if (isset($this->functions[spl_object_id($node)])) {
			unset($this->functions[spl_object_id($node)]);
			$this->functionDepth--;
		} elseif ($this->functionDepth === 0 && $node instanceof Expr\ArrowFunction) {
			array_pop($this->arrowParameters);
		}

		return null;
	}

	/**
	 * @param array<Node> $args
	 */
	private static function readsByName(string $function, array $args): bool
	{
		if ($function === 'extract' || $function === 'get_defined_vars') {
			return true;
		}

		if ($function === 'parse_str' || $function === 'mb_parse_str') {
			return count($args) < 2;
		}

		// PHP < 8 evaluates a string assertion as code.
		$first = $args[0] ?? null;

		return $function === 'assert'
			&& $first instanceof Node\Arg
			&& (
				$first->value instanceof String_
				|| $first->value instanceof Node\Scalar\InterpolatedString
				|| $first->value instanceof Expr\BinaryOp\Concat
			);
	}

	/**
	 * @param array<Node> $args
	 */
	private static function callsScopeFunction(string $function, array $args): bool
	{
		// Of a literal name PHP compiles it as a direct call; it refuses any other dynamic call of these functions.
		$first = $args[0] ?? null;

		return ($function === 'call_user_func' || $function === 'call_user_func_array')
			&& $first instanceof Node\Arg
			&& $first->value instanceof String_
			&& in_array(strtolower(ltrim($first->value->value, '\\')), self::ScopeFunctions, true);
	}

	private function openFunction(Node $node): void
	{
		$this->functions[spl_object_id($node)] = true;
		$this->functionDepth++;
	}

	private function readAll(): void
	{
		$this->all = true;
		$this->valuesAll = true;
	}

	private function isArrowParameter(string $name): bool
	{
		foreach ($this->arrowParameters as $parameters) {
			if (isset($parameters[$name])) {
				return true;
			}
		}

		return false;
	}

	private function compact(Expr\FuncCall $call): void
	{
		$names = [];
		$pending = [];
		foreach ($call->args as $arg) {
			if (!$arg instanceof Node\Arg || $arg->unpack) {
				$this->readAll();

				return;
			}

			$pending[] = $arg->value;
		}

		while ($pending !== []) {
			$value = array_pop($pending);
			if ($value instanceof String_) {
				$names[] = $value->value;
			} elseif ($value instanceof Expr\Array_) {
				foreach ($value->items as $item) {
					if ($item->unpack) {
						$this->readAll();

						return;
					}

					$pending[] = $item->value;
				}
			} else {
				$this->readAll();

				return;
			}
		}

		foreach ($names as $name) {
			$this->names[$name] = true;
			$this->values[$name] = true;
		}
	}

	// Variables only assigned, bound or unset here: their value is not read.
	private function markWritten(Node $node): void
	{
		$targets = [];
		if ($node instanceof Expr\Assign || $node instanceof Expr\AssignRef) {
			$targets[] = $node->var;
		} elseif ($node instanceof Stmt\Foreach_) {
			$targets[] = $node->keyVar;
			$targets[] = $node->valueVar;
		} elseif ($node instanceof Stmt\Catch_) {
			$targets[] = $node->var;
		} elseif ($node instanceof Stmt\Unset_ || $node instanceof Stmt\Global_) {
			$targets = $node->vars;
		} elseif ($node instanceof Node\StaticVar) {
			$targets[] = $node->var;
		}

		while ($targets !== []) {
			$target = array_pop($targets);
			if ($target instanceof Expr\Variable) {
				$this->written[spl_object_id($target)] = true;
			} elseif ($target instanceof Expr\List_ || $target instanceof Expr\Array_) {
				foreach ($target->items as $item) {
					if ($item !== null) {
						$targets[] = $item->value;
					}
				}
			}
		}
	}

	private function enterInFunction(Node $node): void
	{
		if ($node instanceof Stmt\Global_) {
			foreach ($node->vars as $variable) {
				if ($variable instanceof Expr\Variable && is_string($variable->name)) {
					$this->values[$variable->name] = true;
				} else {
					$this->valuesAll = true;
				}
			}

			return;
		}

		if ($node instanceof Expr\Assign && self::globalsKey($node->var) !== null) {
			$this->written[spl_object_id($node->var)] = true;

			return;
		}

		if ($node instanceof Expr\ArrayDimFetch) {
			$key = self::globalsKey($node);
			if ($key !== null) {
				$this->written[spl_object_id($node->var)] = true;
				if (!isset($this->written[spl_object_id($node)])) {
					$this->values[$key] = true;
				}
			}

			return;
		}

		if (
			$node instanceof Expr\Variable
			&& $node->name === 'GLOBALS'
			&& !isset($this->written[spl_object_id($node)])
		) {
			$this->valuesAll = true;
		}
	}

	private static function globalsKey(Node $node): ?string
	{
		return $node instanceof Expr\ArrayDimFetch
			&& $node->var instanceof Expr\Variable
			&& $node->var->name === 'GLOBALS'
			&& $node->dim instanceof String_
				? $node->dim->value
				: null;
	}

}
