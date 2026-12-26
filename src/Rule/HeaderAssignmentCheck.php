<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Rule;

use OriPhpstan\Spaghetti\Includes\SiteFile;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use OriPhpstan\Spaghetti\Summary\SummaryValueExtension;
use OriPhpstan\Spaghetti\Summary\TypeDescriptions;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\Scope;
use PHPStan\Node\VariableAssignNode;
use PHPStan\Rules\RuleLevelHelper;
use PHPStan\Type\ErrorType;
use PHPStan\Type\Type;
use function is_string;

/**
 * The top-level assignments of an included file to the variables its header declares: the writes of an output and an
 * input's assignment of a type its declaration does not accept.
 */
final class HeaderAssignmentCheck
{

	private SummaryStore $store;

	private TypeDescriptions $descriptions;

	private RuleLevelHelper $ruleLevelHelper;

	private SiteFile $siteFile;

	public function __construct(
		SummaryStore $store,
		TypeDescriptions $descriptions,
		RuleLevelHelper $ruleLevelHelper,
		SiteFile $siteFile
	)
	{
		$this->siteFile = $siteFile;
		$this->store = $store;
		$this->descriptions = $descriptions;
		$this->ruleLevelHelper = $ruleLevelHelper;
	}

	/**
	 * A write at the top level of an included file of a variable its header declares as output.
	 *
	 * @param Scope&DependencyTracker $scope
	 * @return array{string, Type}|null the name and the type it assigns
	 */
	public function outputWrite(VariableAssignNode $node, Scope $scope): ?array
	{
		$name = $node->getVariable()->name;
		if (!is_string($name) || $scope->getFunction() !== null || $scope->isInAnonymousFunction()) {
			return null;
		}

		$file = $this->siteFile->of($scope);
		$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::headerKey($file));
		$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::entryKey($file));
		$summary = $this->store->get($file);
		if ($summary === null || !$summary->included || !isset($summary->outputs[$name])) {
			return null;
		}

		return [$name, $scope->getType($node->getAssignedExpr())];
	}

	/**
	 * @param Scope&DependencyTracker $scope
	 * @return array{name: string, declared: Type, assigned: Type}|null
	 */
	public function violation(VariableAssignNode $node, Scope $scope): ?array
	{
		$name = $node->getVariable()->name;
		if (!is_string($name) || $scope->getFunction() !== null || $scope->isInAnonymousFunction()) {
			return null;
		}

		$file = $this->siteFile->of($scope);
		$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::headerKey($file));
		$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::entryKey($file));
		$summary = $this->store->get($file);
		if ($summary === null || !$summary->included) {
			return null;
		}

		// An output is checked where the file leaves to the includer (HeaderOutputEndCollector).
		if (isset($summary->outputs[$name]) || !isset($summary->header[$name])) {
			return null;
		}

		[$description] = $summary->header[$name];
		$declared = $this->descriptions->resolve($description);
		$assignedExpr = $node->getAssignedExpr();
		$found = $this->ruleLevelHelper->findTypeToCheck(
			$scope,
			$assignedExpr,
			'',
			static fn (Type $type): bool => $declared->isSuperTypeOf($type)->yes(),
		);
		if ($found->getType() instanceof ErrorType) {
			return null;
		}

		$assigned = $scope->getType($assignedExpr);

		if ($declared->isSuperTypeOf($assigned)->yes()) {
			return null;
		}

		return ['name' => $name, 'declared' => $declared, 'assigned' => $assigned];
	}

}
