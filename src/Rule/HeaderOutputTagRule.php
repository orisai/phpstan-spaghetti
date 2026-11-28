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
use function sprintf;

/**
 * A header's @var-out tag that does not name a type and a variable.
 *
 * @implements Rule<FileNode>
 */
final class HeaderOutputTagRule implements Rule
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
		$file = $scope->getFile();
		$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::headerKey($file));
		$summary = $this->store->get($file);
		if ($summary === null) {
			return [];
		}

		$errors = [];
		foreach ($summary->invalidOutputs as [$tag, $value, $line]) {
			$errors[] = RuleErrorBuilder::message(sprintf(
				'PHPDoc tag %s has invalid value (%s): it needs a type and a variable.',
				$tag,
				$value,
			))
				->identifier('orisai.spaghetti.headerOutputInvalid')
				->line($line)
				->tip('Declare an output of the included file as @var-out Type $name.')
				->build();
		}

		return $errors;
	}

}
