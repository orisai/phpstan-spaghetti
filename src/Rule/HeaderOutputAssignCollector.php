<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Rule;

use OriPhpstan\Spaghetti\Summary\TypeDescriptions;
use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;
use PHPStan\Node\VariableAssignNode;
use PHPStan\Type\TypeCombinator;

/**
 * What an assignment reported by HeaderVariableAssignTypeRule gives an output beyond its out type.
 *
 * @implements Collector<VariableAssignNode, array{string, string}>
 */
final class HeaderOutputAssignCollector implements Collector
{

	private HeaderAssignmentCheck $check;

	private TypeDescriptions $descriptions;

	public function __construct(HeaderAssignmentCheck $check, TypeDescriptions $descriptions)
	{
		$this->check = $check;
		$this->descriptions = $descriptions;
	}

	public function getNodeType(): string
	{
		return VariableAssignNode::class;
	}

	public function processNode(Node $node, Scope $scope): ?array
	{
		$violation = $this->check->violation($node, $scope);
		if ($violation === null || !$violation['output']) {
			return null;
		}

		return [
			$violation['name'],
			$this->descriptions->describe(TypeCombinator::remove($violation['assigned'], $violation['declared'])),
		];
	}

}
