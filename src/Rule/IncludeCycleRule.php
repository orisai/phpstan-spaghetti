<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Rule;

use OriPhpstan\Spaghetti\Includes\IncludeGraph;
use OriPhpstan\Spaghetti\Includes\IncludePathResolver;
use OriPhpstan\Spaghetti\Includes\SiteFile;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use OriPhpstan\Spaghetti\Summary\SummaryValueExtension;
use PhpParser\Node;
use PhpParser\Node\Expr\Include_;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use function array_map;
use function basename;
use function implode;
use function sprintf;

/**
 * @implements Rule<Include_>
 */
final class IncludeCycleRule implements Rule
{

	private const Tip = 'A plain include runs the file again each time, so the cycle repeats until a condition stops it.'
		. ' Its files are not analysed with the variables of their include sites; use include_once or require_once if the file should run once.';

	private IncludePathResolver $pathResolver;

	private SummaryStore $store;

	private SiteFile $siteFile;

	public function __construct(IncludePathResolver $pathResolver, SummaryStore $store, SiteFile $siteFile)
	{
		$this->siteFile = $siteFile;
		$this->pathResolver = $pathResolver;
		$this->store = $store;
	}

	public function getNodeType(): string
	{
		return Include_::class;
	}

	/**
	 * @param Scope&DependencyTracker $scope
	 */
	public function processNode(Node $node, Scope $scope): array
	{
		$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::GraphKey);
		$errors = [];
		foreach ($this->pathResolver->resolve($node->expr, $this->siteFile->of($scope), $scope) ?? [] as $target) {
			$cycle = $this->store->getCycle(
				IncludeGraph::siteKey($this->siteFile->of($scope), $node->getStartLine(), $target),
			);
			if ($cycle === null) {
				continue;
			}

			$errors[] = RuleErrorBuilder::message(sprintf(
				'File %s is included in a cycle of plain includes (%s).',
				basename($target),
				implode(', ', array_map(static fn (string $file): string => basename($file), $cycle)),
			))
				->identifier('orisai.spaghetti.includeCycle')
				->tip(self::Tip)
				->build();
		}

		return $errors;
	}

}
