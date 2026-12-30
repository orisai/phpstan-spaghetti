<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Rule;

use OriPhpstan\Spaghetti\Seam\SentText;
use OriPhpstan\Spaghetti\Summary\TypeDescriptions;
use PhpParser\Node;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;
use PHPStan\Node\VariableAssignNode;

/**
 * Every write of an output at the top level of an included file: its name, line, position and the type it assigns.
 *
 * @implements Collector<VariableAssignNode, array{string, int, int, string}>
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

	/**
	 * @param Scope&DependencyTracker $scope
	 */
	public function processNode(Node $node, Scope $scope): ?array
	{
		$write = $this->check->outputWrite($node, $scope);
		if ($write === null) {
			return null;
		}

		return SentText::encode([
			$write[0],
			$node->getStartLine(),
			$node->getVariable()->getStartFilePos(),
			$this->descriptions->describe($write[1]),
		]);
	}

}
