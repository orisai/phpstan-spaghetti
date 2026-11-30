<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Seam\Effects;

use PhpParser\Comment\Doc;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeVisitorAbstract;
use function array_pop;
use function count;
use function in_array;
use function is_string;
use function ltrim;
use function preg_match_all;
use function spl_object_id;
use function strtolower;

/**
 * What the per-file selections need besides the tracing core's variable effects, read from the syntax of a top-level
 * statement as the visitors they replace read it: the names `@var` tags mention, calls of a function reaching the scope
 * by name the effects do not see (a qualified name, `assert()` of code, `call_user_func()` of a literal name), the
 * values functions read through `global` and `$GLOBALS`, the destructuring targets, the arguments whose place is an
 * array literal, and the arrow functions with the parameters of those around them.
 */
final class Residue extends NodeVisitorAbstract
{

	private const ScopeFunctions = ['extract', 'compact', 'get_defined_vars', 'parse_str', 'mb_parse_str', 'assert'];

	public const Names = 1;

	public const Values = 2;

	private static int $visits = 0;

	/** @var list<array{array{int, int}, int, string, int}> place, order, name, Names and/or Values */
	public array $reads = [];

	public bool $readAll = false;

	public bool $valuesAll = false;

	/** @var list<array{Node, Expr\List_}> */
	public array $lists = [];

	/** @var list<array{array{int, int}, int, string|null, int}> place, order, name (null: every variable), line */
	public array $writes = [];

	public bool $writeAll = false;

	/** @var array<int, true> */
	public array $writingCalls = [];

	/** @var list<array{Expr\ArrowFunction, array<string, true>}> with the parameters of the arrow functions around */
	public array $arrows = [];

	/** @var list<Expr\Closure|Expr\ArrowFunction> */
	public array $closures = [];

	private int $functionDepth = 0;

	private int $arrowDepth = 0;

	/** @var array<int, true> */
	private array $functions = [];

	/** @var list<array<string, true>> */
	private array $arrowParameters = [];

	/** @var array<int, true> */
	private array $written = [];

	private int $order = 0;

	public static function visits(): int
	{
		return self::$visits;
	}

	public function enterNode(Node $node): ?int
	{
		self::$visits++;
		if ($this->functionDepth > 0) {
			$this->enterInFunction($node);

			if ($node instanceof Node\FunctionLike || $node instanceof Stmt\ClassLike) {
				$this->openFunction($node);
			}

			return null;
		}

		$this->comments($node);

		if ($node instanceof Expr\Closure || $node instanceof Stmt\Function_ || $node instanceof Stmt\ClassLike) {
			if ($node instanceof Expr\Closure) {
				$this->closures[] = $node;
			}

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

			$this->arrows[] = [$node, $this->outerArrowParameters()];
			$this->closures[] = $node;
			$this->arrowParameters[] = $parameters;
			$this->arrowDepth++;

			return null;
		}

		if ($this->arrowDepth === 0) {
			if ($node instanceof Expr\Assign && $node->var instanceof Expr\List_) {
				$this->lists[] = [$node, $node->var];
			} elseif ($node instanceof Stmt\Foreach_ && $node->valueVar instanceof Expr\List_) {
				$this->lists[] = [$node, $node->valueVar];
			}

			if ($node instanceof Expr\CallLike) {
				$this->call($node);
			}
		}

		if ($node instanceof Expr\FuncCall && $node->name instanceof Node\Name) {
			$function = strtolower($node->name->getLast());
			if (
				strtolower($node->name->toString()) !== $function
				|| in_array($function, ['assert', 'call_user_func', 'call_user_func_array'], true)
			) {
				$this->readsByName($node, $function);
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
			$this->arrowDepth--;
		}

		return null;
	}

	/**
	 * @return array<string, true>
	 */
	private function outerArrowParameters(): array
	{
		$names = [];
		foreach ($this->arrowParameters as $parameters) {
			$names += $parameters;
		}

		return $names;
	}

	// A namespace statement holds the statements the selections take one by one; only its own comments are read here.
	public function enterNamespace(Stmt\Namespace_ $namespace): void
	{
		self::$visits++;
		$this->comments($namespace);
	}

	private function comments(Node $node): void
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
					$this->reads[] = [self::at($node), $this->order++, $name, self::Names];
				}
			}
		}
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
				$this->writingCalls[spl_object_id($call)] = true;
				if (strtolower($call->name->toString()) !== $function) {
					$this->writeAll = true;
				}

				return;
			}
		}

		foreach ($call->getArgs() as $arg) {
			if ($arg->value instanceof Expr\Array_ || $arg->value instanceof Expr\List_) {
				continue;
			}

			$root = $arg->value;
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
					continue 2;
				}

				$root = $root->var;
			}

			if (!$root instanceof Expr\List_ && !$root instanceof Expr\Array_) {
				continue;
			}

			foreach ((new NodeFinder())->findInstanceOf([$root], Expr\Variable::class) as $variable) {
				$this->writes[] = [
					self::at($call),
					$this->order++,
					is_string($variable->name) ? $variable->name : null,
					$variable->getStartLine(),
				];
			}
		}
	}

	private function readsByName(Expr\FuncCall $call, string $function): void
	{
		if ($function === 'compact') {
			$names = Selection::compactedNames($call);
			if ($names === null) {
				$this->readAll = true;
				$this->valuesAll = true;

				return;
			}

			foreach ($names as $name) {
				$this->reads[] = [self::at($call), $this->order++, $name, self::Names | self::Values];
			}

			return;
		}

		if (Selection::readsByName($function, $call->args) || self::callsScopeFunction($function, $call->args)) {
			$this->readAll = true;
			$this->valuesAll = true;
		}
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

	private function enterInFunction(Node $node): void
	{
		if ($node instanceof Stmt\Global_) {
			foreach ($node->vars as $variable) {
				if ($variable instanceof Expr\Variable && is_string($variable->name)) {
					$this->reads[] = [self::at($variable), $this->order++, $variable->name, self::Values];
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
					$this->reads[] = [self::at($node), $this->order++, $key, self::Values];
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

	/**
	 * Where a node is in the order the replaced visitors met it: by its start, an enclosing node first.
	 *
	 * @return array{int, int}
	 */
	public static function at(Node $node): array
	{
		return [$node->getStartFilePos(), -$node->getEndFilePos()];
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
