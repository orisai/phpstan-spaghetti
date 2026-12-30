<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Rule;

use OriPhpstan\Spaghetti\Includes\TopLevelTries;
use OriPhpstan\Spaghetti\Seam\SentText;
use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;
use PHPStan\Node\FileNode;

/**
 * The top-level throws a top-level try with a catch encloses, with the classes of the enclosing tries' catches
 * (Includes\TopLevelTries).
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
		$caught = TopLevelTries::of($node->getNodes());

		return $caught === [] ? null : SentText::encode($caught);
	}

}
