<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Summary;

use OriPhpstan\Spaghetti\Typing\Seed;
use OriPhpstan\Spaghetti\Typing\SeedStatement;
use OriPhpstan\Spaghetti\Typing\SeedVisitor;
use PhpParser\Node;
use PhpParser\Node\Expr\Include_;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor;
use PhpParser\NodeVisitor\CloningVisitor;
use PhpParser\NodeVisitorAbstract;
use function array_merge;
use function array_reverse;

/**
 * The statements of a page nothing includes that decide what its includes get.
 */
final class PageStatements
{

	/**
	 * The statements up to the last one with such an include and its markers, without the declarations before it that
	 * have none; the end marker always.
	 *
	 * @template T of Node
	 * @param array<T> $nodes
	 * @param array<int, true> $sites the positions of the includes that get something of the page
	 * @return list<T>
	 */
	public static function before(array $nodes, array $sites): array
	{
		$end = [];
		$kept = [];
		$isNeeded = false;
		foreach (array_reverse($nodes) as $node) {
			if ($node instanceof SeedStatement && $node->seed === Seed::End) {
				$end = [$node];

				continue;
			}

			if ($node->getAttribute(SeedVisitor::SyntheticAttribute) === true) {
				$kept[] = $node;

				continue;
			}

			$hasSite = self::hasSite($node, $sites);
			if ($node instanceof Stmt\Namespace_) {
				$statements = $isNeeded ? $node->stmts : self::before($node->stmts, $sites);
				$node = clone $node;
				$node->stmts = $statements;
				$kept[] = $node;
			} elseif ($hasSite) {
				$kept[] = $node;
			} elseif (!$isNeeded) {
				// The markers after it are of no include that is needed.
				$kept = [];
			} elseif (!$node instanceof Stmt\Function_ && !$node instanceof Stmt\ClassLike) {
				$kept[] = $node;
			}

			$isNeeded = $isNeeded || $hasSite;
		}

		return array_merge(array_reverse($kept), $end);
	}

	/**
	 * The statements without the functions and classes they declare, the bodies of which do nothing to the variables.
	 *
	 * @template T of Node
	 * @param array<T> $nodes
	 * @return array<T>
	 */
	public static function withoutDeclarations(array $nodes): array
	{
		$traverser = new NodeTraverser(new CloningVisitor(), new class extends NodeVisitorAbstract {

			public function leaveNode(Node $node): ?int
			{
				return $node instanceof Stmt\Function_ || ($node instanceof Stmt\ClassLike && $node->name !== null)
					? NodeVisitor::REMOVE_NODE
					: null;
			}

		});
		/** @var array<T> $kept */
		$kept = $traverser->traverse($nodes);

		return $kept;
	}

	/**
	 * @param array<int, true> $sites
	 */
	private static function hasSite(Node $node, array $sites): bool
	{
		return (new NodeFinder())->findFirst(
			$node,
			// The includes of a trait are met where a class uses it.
			static fn (Node $inner): bool => $inner instanceof Stmt\TraitUse
				|| ($inner instanceof Include_ && isset($sites[$inner->getStartFilePos()])),
		) !== null;
	}

}
