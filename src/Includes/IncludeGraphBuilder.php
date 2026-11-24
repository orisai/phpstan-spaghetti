<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Includes;

use PhpParser\Node;
use PhpParser\Node\Expr\Include_;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;
use PHPStan\Parser\Parser;
use PHPStan\Parser\ParserErrorsException;

final class IncludeGraphBuilder
{

	private Parser $parser;

	private IncludePathResolver $pathResolver;

	public function __construct(Parser $parser, IncludePathResolver $pathResolver)
	{
		$this->parser = $parser;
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
		try {
			$nodes = $this->parser->parseFile($file);
		} catch (ParserErrorsException $e) {
			return [];
		}

		$pathResolver = $this->pathResolver;
		$visitor = new class ($file, $pathResolver) extends NodeVisitorAbstract {

			/** @var list<IncludeSite> */
			public array $sites = [];

			private string $file;

			private IncludePathResolver $pathResolver;

			private int $functionDepth = 0;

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

				if ($node instanceof Include_) {
					$this->sites[] = new IncludeSite(
						$this->file,
						$node->getStartLine(),
						$node->type,
						$this->functionDepth > 0,
						$this->pathResolver->resolve($node->expr, $this->file),
					);
				}

				return null;
			}

			public function leaveNode(Node $node): ?Node
			{
				if ($node instanceof Node\FunctionLike) {
					$this->functionDepth--;
				}

				return null;
			}

		};

		$traverser = new NodeTraverser();
		$traverser->addVisitor($visitor);
		$traverser->traverse($nodes);

		return $visitor->sites;
	}

}
