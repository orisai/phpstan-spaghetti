<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Rule;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;
use PHPStan\Node\FileNode;
use function array_pop;

/**
 * The positions of the top-level throw statements a top-level try with a catch encloses: control goes on in the file.
 *
 * @implements Collector<FileNode, list<int>>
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
		$pending = [[$node->getNodes(), false]];
		while ($pending !== []) {
			[$statements, $inTry] = array_pop($pending);
			foreach ($statements as $statement) {
				if ($statement instanceof Stmt\Expression && $statement->expr instanceof Expr\Throw_) {
					if ($inTry) {
						$caught[] = $statement->getStartFilePos();
					}

					continue;
				}

				if ($statement instanceof Stmt\TryCatch) {
					$pending[] = [$statement->stmts, $inTry || $statement->catches !== []];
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

}
