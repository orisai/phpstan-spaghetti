<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Rule;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor;
use PhpParser\NodeVisitorAbstract;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;
use PHPStan\Node\FileNode;
use function array_pop;

/**
 * The top-level throws (statements, and expressions in a top-level statement) a top-level try with a catch encloses, each with the classes the catches of the
 * enclosing tries accept, the innermost try first: a throw one of them catches goes on in the file.
 *
 * @implements Collector<FileNode, list<array{int, list<list<string>>}>>
 */
final class HeaderOutputCaughtCollector implements Collector
{

	public function getNodeType(): string
	{
		return FileNode::class;
	}

	public function processNode(Node $node, Scope $scope): ?array
	{
		$caught = [];
		$pending = [[$node->getNodes(), []]];
		while ($pending !== []) {
			[$statements, $inTry] = array_pop($pending);
			foreach ($statements as $statement) {
				if ($inTry !== []) {
					foreach (self::throwsIn($statement) as $position) {
						$caught[] = [$position, $inTry];
					}
				}

				if ($statement instanceof Stmt\TryCatch) {
					$classes = [];
					foreach ($statement->catches as $catch) {
						foreach ($catch->types as $type) {
							$classes[] = $type->toString();
						}
					}

					$pending[] = [$statement->stmts, $classes !== [] ? [$classes, ...$inTry] : $inTry];
					foreach ($statement->catches as $catch) {
						$pending[] = [$catch->stmts, $inTry];
					}

					if ($statement->finally !== null) {
						$pending[] = [$statement->finally->stmts, $inTry];
					}

					continue;
				}

				if ($statement instanceof Node\FunctionLike || $statement instanceof Stmt\ClassLike) {
					continue;
				}

				$nested = [];
				if ($statement instanceof Stmt\If_) {
					$nested = $statement->stmts;
					foreach ($statement->elseifs as $elseIf) {
						$pending[] = [$elseIf->stmts, $inTry];
					}

					if ($statement->else !== null) {
						$pending[] = [$statement->else->stmts, $inTry];
					}
				} elseif ($statement instanceof Stmt\Switch_) {
					foreach ($statement->cases as $case) {
						$pending[] = [$case->stmts, $inTry];
					}
				} elseif (
					$statement instanceof Stmt\For_
					|| $statement instanceof Stmt\Foreach_
					|| $statement instanceof Stmt\While_
					|| $statement instanceof Stmt\Do_
					|| $statement instanceof Stmt\Block
					|| $statement instanceof Stmt\Declare_
				) {
					$nested = $statement->stmts ?? [];
				}

				$pending[] = [$nested, $inTry];
			}
		}

		return $caught === [] ? null : $caught;
	}

	/**
	 * The positions of the throws of a statement, outside the statements it nests, functions and classes.
	 *
	 * @return list<int>
	 */
	private static function throwsIn(Node $statement): array
	{
		$visitor = new class ($statement) extends NodeVisitorAbstract {

			private Node $statement;

			/** @var list<int> */
			public array $positions = [];

			public function __construct(Node $statement)
			{
				$this->statement = $statement;
			}

			public function enterNode(Node $node): ?int
			{
				if ($node instanceof Expr\Throw_) {
					$this->positions[] = $node->getStartFilePos();
				}

				return $node instanceof Node\FunctionLike
					|| $node instanceof Stmt\ClassLike
					|| (
						$node instanceof Stmt
						&& $node !== $this->statement
						&& !$node instanceof Stmt\ElseIf_
						&& !$node instanceof Stmt\Case_
					)
					? NodeVisitor::DONT_TRAVERSE_CHILDREN
					: null;
			}

		};
		(new NodeTraverser($visitor))->traverse([$statement]);

		return $visitor->positions;
	}

}
