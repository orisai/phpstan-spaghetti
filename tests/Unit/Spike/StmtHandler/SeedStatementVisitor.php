<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Spike\StmtHandler;

use PhpParser\Node;
use PhpParser\Node\Expr\Include_;
use PhpParser\Node\Stmt;
use PhpParser\NodeVisitorAbstract;
use function array_splice;
use function array_values;

final class SeedStatementVisitor extends NodeVisitorAbstract
{

	/**
	 * @param array<Node> $nodes
	 * @return array<Node>
	 */
	public function beforeTraverse(array $nodes): array
	{
		$nodes = array_values($nodes);
		foreach ($nodes as $i => $node) {
			if ($node instanceof Stmt\Declare_ || $node instanceof Stmt\Nop || $node instanceof Stmt\InlineHTML) {
				continue;
			}

			$line = $node->getStartLine();
			array_splice($nodes, $i, 0, [new SeedStatement(null, ['startLine' => $line, 'endLine' => $line])]);

			break;
		}

		return $nodes;
	}

	/**
	 * @return array<Node>|null
	 */
	public function leaveNode(Node $node): ?array
	{
		if (!$node instanceof Stmt\Expression || !$node->expr instanceof Include_) {
			return null;
		}

		$line = $node->getEndLine();

		return [$node, new SeedStatement($node->expr, ['startLine' => $line, 'endLine' => $line])];
	}

}
