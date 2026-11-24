<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Rule;

use OriPhpstan\Spaghetti\Summary\SummaryStore;
use OriPhpstan\Spaghetti\Summary\SummaryValueExtension;
use PhpParser\Node;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\Scope;
use PHPStan\Node\FileNode;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * @implements Rule<FileNode>
 */
final class SummaryNotSettledRule implements Rule
{

	private SummaryStore $store;

	public function __construct(SummaryStore $store)
	{
		$this->store = $store;
	}

	public function getNodeType(): string
	{
		return FileNode::class;
	}

	/**
	 * @param Scope&DependencyTracker $scope
	 */
	public function processNode(Node $node, Scope $scope): array
	{
		$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::GraphKey);
		if (!$this->store->isUnsettled($scope->getFile())) {
			return [];
		}

		return [
			RuleErrorBuilder::message(
				'The variables flowing into and out of this file through includes did not settle; they may be imprecise.',
			)
				->identifier('orisai.spaghetti.summaryNotSettled')
				->line(1)
				->tip('Each pass over the include graph changed them again; please report the files involved.')
				->build(),
		];
	}

}
