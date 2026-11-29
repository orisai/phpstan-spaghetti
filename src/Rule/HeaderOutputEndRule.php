<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Rule;

use OriPhpstan\Spaghetti\Summary\TypeDescriptions;
use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Node\CollectedDataNode;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\NeverType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\VerbosityLevel;
use function array_values;
use function in_array;
use function sprintf;

/**
 * What HeaderOutputEndCollector found where an included file goes back to its includer (the end, a return, a throw no
 * top-level try catches): a wrong type at the writes that give it, otherwise at that point.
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
		$writes = [];
		foreach ($node->get(HeaderOutputAssignCollector::class) as $file => $assignments) {
			foreach ($assignments as [$name, $line, $position, $description]) {
				$writes[$file][$name][] = [$line, $position, $this->descriptions->resolve($description)];
			}
		}

		$caught = [];
		foreach ($node->get(HeaderOutputCaughtCollector::class) as $file => $lists) {
			foreach ($lists as $positions) {
				foreach ($positions as $position) {
					$caught[$file][$position] = true;
				}
			}
		}

		$errors = [];
		$reported = [];
		foreach ($node->get(HeaderOutputEndCollector::class) as $file => $ends) {
			foreach ($ends as $findings) {
				foreach ($findings as [$identifier, $message, $tip, $line, $name, $beyond, $position, $stop, $declared, $given, $reaching]) {
					if (isset($caught[$file][$position])) {
						continue;
					}

					$writeLines = $beyond !== null
						? $this->offendingWrites($writes[$file][$name] ?? [], $position, $reaching, $declared, $beyond)
						: [];
					if ($writeLines === []) {
						$errors[] = RuleErrorBuilder::message($message)
							->identifier($identifier)
							->tip($tip)
							->file($file)
							->line($line)
							->build();

						continue;
					}

					$declaredType = $this->descriptions->resolve($declared);
					$givenType = $this->descriptions->resolve($given);
					$verbosity = VerbosityLevel::getRecommendedLevelByType($declaredType, $givenType);
					foreach ($writeLines as $writeLine) {
						if (isset($reported[$file][$name][$writeLine])) {
							continue;
						}

						$reported[$file][$name][$writeLine] = true;
						$errors[] = RuleErrorBuilder::message(sprintf(
							'Variable $%s declared as output by the file header expects %s, %s given %s, written here.',
							$name,
							$declaredType->describe($verbosity),
							$givenType->describe($verbosity),
							$stop,
						))
							->identifier($identifier)
							->tip($tip)
							->file($file)
							->line($writeLine)
							->build();
					}
				}
			}
		}

		return $errors;
	}

	/**
	 * The writes reaching the stopping point whose assigned type still carries what the declaration does not accept;
	 * without the reaching writes (a loop PHPStan generalised them in), the writes before it in the source.
	 *
	 * @param list<array{int, int, Type}> $writes
	 * @param list<int>|null $reaching
	 * @return list<int>
	 */
	private function offendingWrites(
		array $writes,
		int $position,
		?array $reaching,
		string $declared,
		string $beyond
	): array
	{
		$declaredType = $this->descriptions->resolve($declared);
		$beyondType = $this->descriptions->resolve($beyond);
		$lines = [];
		foreach ($writes as [$line, $writePosition, $assigned]) {
			if (
				($reaching !== null ? !in_array($writePosition, $reaching, true) : $writePosition >= $position)
				|| $declaredType->isSuperTypeOf($assigned)->yes()
				|| TypeCombinator::intersect($assigned, $beyondType) instanceof NeverType
			) {
				continue;
			}

			$lines[$line] = $line;
		}

		return array_values($lines);
	}

}
