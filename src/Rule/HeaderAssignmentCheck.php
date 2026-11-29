<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Rule;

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
 * An assignment at the top level of an included file giving a variable its header declares a type the declaration does
 * not accept: an output against its out type (as PHPStan checks a @param-out parameter), an input against its type.
 */
final class HeaderAssignmentCheck
{

	private SummaryStore $store;

	private TypeDescriptions $descriptions;

	private RuleLevelHelper $ruleLevelHelper;

	public function __construct(SummaryStore $store, TypeDescriptions $descriptions, RuleLevelHelper $ruleLevelHelper)
	{
		$this->store = $store;
		$this->descriptions = $descriptions;
		$this->ruleLevelHelper = $ruleLevelHelper;
	}

	/**
	 * A write at the top level of an included file of a variable its header declares as output: its name and the type
	 * it assigns.
	 *
	 * @param Scope&DependencyTracker $scope
	 * @return array{string, Type}|null
	 */
	public function outputWrite(VariableAssignNode $node, Scope $scope): ?array
	{
		$name = $node->getVariable()->name;
		if (!is_string($name) || $scope->getFunction() !== null || $scope->isInAnonymousFunction()) {
			return null;
		}

		$file = $scope->getFile();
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
	 * @return array{name: string, output: bool, declared: Type, assigned: Type, line: int}|null
	 */
	public function violation(VariableAssignNode $node, Scope $scope): ?array
	{
		$name = $node->getVariable()->name;
		if (!is_string($name) || $scope->getFunction() !== null || $scope->isInAnonymousFunction()) {
			return null;
		}

		$file = $scope->getFile();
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

		$output = false;
		[$description, $line] = $summary->header[$name];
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

		return ['name' => $name, 'output' => $output, 'declared' => $declared, 'assigned' => $assigned, 'line' => $line];
	}

}
