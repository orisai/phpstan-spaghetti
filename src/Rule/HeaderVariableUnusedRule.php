<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Rule;

use OriPhpstan\Spaghetti\Includes\SiteFile;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use OriPhpstan\Spaghetti\Summary\SummaryValueExtension;
use PhpParser\Node;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\Scope;
use PHPStan\Node\FileNode;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use function sprintf;

/**
 * @implements Rule<FileNode>
 */
final class HeaderVariableUnusedRule implements Rule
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
		$file = SiteFile::of($scope);
		$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::headerKey($file));
		$summary = $this->store->get($file);
		if ($summary === null) {
			return [];
		}

		$errors = [];
		foreach ($summary->header as $name => [, $line, $read]) {
			if ($read) {
				continue;
			}

			$errors[] = RuleErrorBuilder::message(sprintf(
				'Variable $%s declared by the file header is never read by the file or the files it includes.',
				$name,
			))
				->identifier('orisai.spaghetti.headerVariableUnused')
				->line($line)
				->tip(
					'The tag can be removed; while it declares the variable, every include site still has to pass it.',
				)
				->build();
		}

		return $errors;
	}

}
