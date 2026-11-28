<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Rule;

use OriPhpstan\Spaghetti\Summary\TypeDescriptions;
use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Node\CollectedDataNode;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\TypeCombinator;

/**
 * What HeaderOutputEndCollector found where an included file returns, except a wrong type the reported assignments of
 * the output explain: every part of it the declaration does not accept was given by an assignment
 * HeaderVariableAssignTypeRule reported (a wrong last assignment is reported at the assignment only).
 *
 * @implements Rule<CollectedDataNode>
 */
final class HeaderOutputEndRule implements Rule
{

	private TypeDescriptions $descriptions;

	public function __construct(TypeDescriptions $descriptions)
	{
		$this->descriptions = $descriptions;
	}

	public function getNodeType(): string
	{
		return CollectedDataNode::class;
	}

	public function processNode(Node $node, Scope $scope): array
	{
		$assigned = [];
		foreach ($node->get(HeaderOutputAssignCollector::class) as $file => $assignments) {
			foreach ($assignments as [$name, $description]) {
				$assigned[$file][$name][] = $this->descriptions->resolve($description);
			}
		}

		$errors = [];
		foreach ($node->get(HeaderOutputEndCollector::class) as $file => $ends) {
			foreach ($ends as $findings) {
				foreach ($findings as [$identifier, $message, $tip, $line, $name, $beyond]) {
					if (
						$beyond !== null
						&& isset($assigned[$file][$name])
						&& TypeCombinator::union(...$assigned[$file][$name])->isSuperTypeOf(
							$this->descriptions->resolve($beyond),
						)->yes()
					) {
						continue;
					}

					$errors[] = RuleErrorBuilder::message($message)
						->identifier($identifier)
						->tip($tip)
						->file($file)
						->line($line)
						->build();
				}
			}
		}

		return $errors;
	}

}
