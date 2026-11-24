<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Includes;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor;
use PhpParser\NodeVisitorAbstract;
use PHPStan\Parser\Parser;
use PHPStan\Parser\ParserErrorsException;
use function array_merge;
use function array_unique;
use function array_values;
use function strtolower;

final class ConstantTableBuilder
{

	private Parser $parser;

	public function __construct(Parser $parser)
	{
		$this->parser = $parser;
	}

	/**
	 * @param list<string> $files
	 */
	public function build(array $files, IncludePathResolver $resolver, ConstantTable $table): void
	{
		/** @var array<string, list<array{Expr, string}>> $definitions */
		$definitions = [];
		foreach ($files as $file) {
			try {
				$nodes = $this->parser->parseFile($file);
			} catch (ParserErrorsException $e) {
				continue;
			}

			$visitor = new class ($file) extends NodeVisitorAbstract {

				/** @var list<array{string, Expr, string}> */
				public array $found = [];

				private string $file;

				public function __construct(string $file)
				{
					$this->file = $file;
				}

				public function enterNode(Node $node): ?int
				{
					if ($node instanceof Node\FunctionLike || $node instanceof Stmt\ClassLike) {
						return NodeVisitor::DONT_TRAVERSE_CHILDREN;
					}

					if (
						$node instanceof FuncCall
						&& $node->name instanceof Name
						&& strtolower($node->name->toString()) === 'define'
						&& isset($node->args[0], $node->args[1])
						&& $node->args[0] instanceof Arg
						&& $node->args[0]->value instanceof String_
						&& $node->args[1] instanceof Arg
					) {
						$this->found[] = [$node->args[0]->value->value, $node->args[1]->value, $this->file];
					} elseif ($node instanceof Stmt\Const_) {
						foreach ($node->consts as $const) {
							$name = $const->namespacedName !== null
								? $const->namespacedName->toString()
								: $const->name->toString();
							$this->found[] = [$name, $const->value, $this->file];
						}
					}

					return null;
				}

			};
			$traverser = new NodeTraverser();
			$traverser->addVisitor($visitor);
			$traverser->traverse($nodes);
			foreach ($visitor->found as [$name, $value, $definingFile]) {
				$definitions[$name][] = [$value, $definingFile];
			}
		}

		// Constants defined through other constants resolve once those are known; a few rounds settle every chain.
		$constants = [];
		for ($round = 0; $round < 4; $round++) {
			$table->replace($constants);
			$next = [];
			foreach ($definitions as $name => $values) {
				$strings = [];
				foreach ($values as [$value, $definingFile]) {
					$folded = $resolver->fold($value, $definingFile, null);
					if ($folded === null) {
						$strings = null;

						break;
					}

					$strings = array_merge($strings, $folded);
				}

				$next[$name] = $strings === null ? null : array_values(array_unique($strings));
			}

			if ($next === $constants) {
				break;
			}

			$constants = $next;
		}

		$table->replace($constants);
	}

}
