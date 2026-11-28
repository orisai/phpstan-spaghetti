<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Rule;

use OriPhpstan\Spaghetti\Summary\SummaryStore;
use OriPhpstan\Spaghetti\Summary\SummaryValueExtension;
use OriPhpstan\Spaghetti\Summary\TypeDescriptions;
use PhpParser\Node;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\Scope;
use PHPStan\Node\VariableAssignNode;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Rules\RuleLevelHelper;
use PHPStan\Type\ErrorType;
use PHPStan\Type\Type;
use PHPStan\Type\VerbosityLevel;
use function is_string;
use function sprintf;

/**
 * @implements Rule<VariableAssignNode>
 */
final class HeaderVariableAssignTypeRule implements Rule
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

	public function getNodeType(): string
	{
		return VariableAssignNode::class;
	}

	/**
	 * @param Scope&DependencyTracker $scope
	 */
	public function processNode(Node $node, Scope $scope): array
	{
		$name = $node->getVariable()->name;
		if (!is_string($name) || $scope->getFunction() !== null || $scope->isInAnonymousFunction()) {
			return [];
		}

		$file = $scope->getFile();
		$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::headerKey($file));
		$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::entryKey($file));
		$summary = $this->store->get($file);
		if ($summary === null || !$summary->included) {
			return [];
		}

		// An output is checked against its out type, as PHPStan checks a parameter with @param-out.
		$output = isset($summary->outputs[$name]);
		if ($output) {
			[$description, $line] = $summary->outputs[$name];
		} elseif (isset($summary->header[$name])) {
			[$description, $line] = $summary->header[$name];
		} else {
			return [];
		}

		$declared = $this->descriptions->resolve($description);
		$assignedExpr = $node->getAssignedExpr();
		$found = $this->ruleLevelHelper->findTypeToCheck(
			$scope,
			$assignedExpr,
			'',
			static fn (Type $type): bool => $declared->isSuperTypeOf($type)->yes(),
		);
		if ($found->getType() instanceof ErrorType) {
			return [];
		}

		$assigned = $scope->getType($assignedExpr);
		if ($declared->isSuperTypeOf($assigned)->yes()) {
			return [];
		}

		$verbosity = VerbosityLevel::getRecommendedLevelByType($declared, $assigned);

		return [
			RuleErrorBuilder::message(sprintf(
				'Variable $%s declared %sby the file header expects %s, %s assigned.',
				$name,
				$output ? 'as output ' : '',
				$declared->describe($verbosity),
				$assigned->describe($verbosity),
			))
				->identifier(
					$output ? 'orisai.spaghetti.headerOutputType' : 'orisai.spaghetti.headerVariableAssignType',
				)
				->tip(sprintf(
					$output
						? 'The header declares it on line %d; the include sites continue with the declared type.'
						: 'The header declares it on line %d; the include sites continue with what the file assigns.',
					$line,
				))
				->build(),
		];
	}

}
