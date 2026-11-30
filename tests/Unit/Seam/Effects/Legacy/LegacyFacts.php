<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Seam\Effects\Legacy;

use PhpParser\Node;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp;
use PhpParser\Node\Expr\AssignRef;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor;
use PhpParser\NodeVisitorAbstract;
use function is_string;

// The per-file facts' read and write sets as the package computed them before they became selections over the tracing
// core's variable effects, kept for the differential test until the corrected semantics replace them (step 3b).
final class LegacyFacts
{

	public static int $visits = 0;

	/**
	 * @param array<Node> $nodes
	 */
	public static function written(array $nodes): WrittenVariablesVisitor
	{
		$visitor = new WrittenVariablesVisitor();
		self::traverse($nodes, $visitor);

		return $visitor;
	}

	/**
	 * @param array<Node> $nodes
	 */
	public static function read(array $nodes): ReadVariablesVisitor
	{
		$visitor = new ReadVariablesVisitor();
		self::traverse($nodes, $visitor);

		return $visitor;
	}

	/**
	 * @return array<string, true>|null
	 */
	public static function assignedNames(Stmt $stmt): ?array
	{
		if (
			!$stmt instanceof Stmt\Expression
			|| (!$stmt->expr instanceof Assign && !$stmt->expr instanceof AssignRef && !$stmt->expr instanceof AssignOp)
		) {
			return null;
		}

		$names = [];
		$counter = self::counter();
		(new NodeTraverser($counter))->traverse([$stmt->expr->var]);
		foreach ((new NodeFinder())->findInstanceOf([$stmt->expr->var], Variable::class) as $variable) {
			if (is_string($variable->name)) {
				$names[$variable->name] = true;
			}
		}

		return $names;
	}

	/**
	 * @param array<Node> $nodes
	 */
	private static function traverse(array $nodes, NodeVisitor $visitor): void
	{
		$traverser = new NodeTraverser();
		$traverser->addVisitor($visitor);
		$traverser->addVisitor(self::counter());
		$traverser->traverse($nodes);
	}

	// Counts the nodes a traversal enters; a visitor before it that skips children skips them here too.
	private static function counter(): NodeVisitor
	{
		return new class extends NodeVisitorAbstract {

			public function enterNode(Node $node): ?int
			{
				LegacyFacts::$visits++;

				return null;
			}

		};
	}

}
