<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Includes;

use PhpParser\Node;
use PhpParser\Node\Expr\Include_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;

final class IncludeGraphBuilder
{

	private SourceFiles $sources;

	private IncludePathResolver $pathResolver;

	public function __construct(SourceFiles $sources, IncludePathResolver $pathResolver)
	{
		$this->sources = $sources;
		$this->pathResolver = $pathResolver;
	}

	/**
	 * @param list<string> $files
	 */
	public function build(array $files): IncludeGraph
	{
		$sitesByFile = [];
		foreach ($files as $file) {
			$sitesByFile[$file] = $this->collect($file);
		}

		return new IncludeGraph($sitesByFile);
	}

	/**
	 * @return list<IncludeSite>
	 */
	private function collect(string $file): array
	{
		$nodes = $this->sources->parse($file);

		$pathResolver = $this->pathResolver;
		$visitor = new class ($file, $pathResolver) extends NodeVisitorAbstract {

			/** @var list<IncludeSite> */
			public array $sites = [];

			private string $file;

			private IncludePathResolver $pathResolver;

			private int $functionDepth = 0;

			private int $loopDepth = 0;

			public function __construct(string $file, IncludePathResolver $pathResolver)
			{
				$this->file = $file;
				$this->pathResolver = $pathResolver;
			}

			public function enterNode(Node $node): ?Node
			{
				if ($node instanceof Node\FunctionLike) {
					$this->functionDepth++;
				}

				if (self::isLoop($node)) {
					$this->loopDepth++;
				}

				if ($node instanceof Include_) {
					$this->sites[] = new IncludeSite(
						$this->file,
						$node->getStartLine(),
						$node->type,
						$this->functionDepth > 0,
						$this->loopDepth > 0,
						$this->pathResolver->resolve($node->expr, $this->file),
					);
				}

				return null;
			}

			private static function isLoop(Node $node): bool
			{
				return $node instanceof Node\Stmt\For_
					|| $node instanceof Node\Stmt\Foreach_
					|| $node instanceof Node\Stmt\While_
					|| $node instanceof Node\Stmt\Do_;
			}

			public function leaveNode(Node $node): ?Node
			{
				if ($node instanceof Node\FunctionLike) {
					$this->functionDepth--;
				}

				if (self::isLoop($node)) {
					$this->loopDepth--;
				}

				return null;
			}

		};

		$traverser = new NodeTraverser();
		$traverser->addVisitor($visitor);
		$traverser->traverse($nodes);
		// A goto may jump back, so any site may run again.
		if ((new NodeFinder())->findFirstInstanceOf($nodes, Node\Stmt\Goto_::class) !== null) {
			foreach ($visitor->sites as $site) {
				$site->inLoop = true;
			}
		}

		return $visitor->sites;
	}

}
