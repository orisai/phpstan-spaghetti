<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Rule;

use PhpParser\Node;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\Scope;
use PHPStan\Node\VariableAssignNode;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\VerbosityLevel;
use function sprintf;

/**
 * @implements Rule<VariableAssignNode>
 */
final class HeaderVariableAssignTypeRule implements Rule
{

	private HeaderAssignmentCheck $check;

	public function __construct(HeaderAssignmentCheck $check)
	{
		$this->check = $check;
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
		$violation = $this->check->violation($node, $scope);
		if ($violation === null) {
			return [];
		}

		['name' => $name, 'declared' => $declared, 'assigned' => $assigned, 'line' => $line] = $violation;
		$verbosity = VerbosityLevel::getRecommendedLevelByType($declared, $assigned);

		return [
			RuleErrorBuilder::message(sprintf(
				'Variable $%s declared by the file header expects %s, %s assigned.',
				$name,
				$declared->describe($verbosity),
				$assigned->describe($verbosity),
			))
				->identifier('orisai.spaghetti.headerVariableAssignType')
				->tip(sprintf(
					'The header declares it on line %d; the include sites continue with what the file assigns.',
					$line,
				))
				->build(),
		];
	}

}
