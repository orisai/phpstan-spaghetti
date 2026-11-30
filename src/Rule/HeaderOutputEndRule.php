<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Rule;

use OriPhpstan\Spaghetti\Summary\TypeDescriptions;
use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Node\CollectedDataNode;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\NeverType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\VerbosityLevel;
use function count;
use function implode;
use function in_array;
use function sprintf;
use function usort;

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
				$writes[$file][$name][] = [$line, $position, $this->descriptions->resolve($description), []];
			}
		}

		foreach ($node->get(HeaderOutputIncludeCollector::class) as $file => $lists) {
			foreach ($lists as $includes) {
				foreach ($includes as [$name, $line, $position, $description, $targets]) {
					$writes[$file][$name][] = [$line, $position, $this->descriptions->resolve($description), $targets];
				}
			}
		}

		$caught = [];
		foreach ($node->get(HeaderOutputCaughtCollector::class) as $file => $lists) {
			foreach ($lists as $throws) {
				foreach ($throws as [$position, $tries]) {
					$caught[$file][$position] = $tries;
				}
			}
		}

		$errors = [];
		$reported = [];
		$stops = [];
		foreach ([HeaderOutputEndCollector::class, HeaderOutputThrowCollector::class] as $collector) {
			foreach ($node->get($collector) as $file => $ends) {
				foreach ($ends as $findings) {
					$stops[$file][] = $findings;
				}
			}
		}

		foreach ($stops as $file => $ends) {
			// In the order of the file: a write is reported with the first stopping point it reaches.
			usort($ends, static fn (array $a, array $b): int => $a[0][6] <=> $b[0][6]);
			foreach ($ends as $findings) {
				foreach ($findings as [$identifier, $message, $tip, $line, $name, $beyond, $position, $stop, $declared, $given, $reaching, $thrown]) {
					if ($thrown !== null && $this->isCaught($caught[$file][$position] ?? [], $thrown)) {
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
					foreach ($writeLines as $writeLine => $targets) {
						if (isset($reported[$file][$name][$writeLine])) {
							continue;
						}

						$reported[$file][$name][$writeLine] = true;
						$files = $targets !== null && count($targets) === 1 ? 'file' : 'files';
						if ($targets === null) {
							$by = 'possibly written by an include the package cannot follow';
						} elseif ($targets === []) {
							$by = 'written here';
						} else {
							$by = sprintf('written by included %s %s', $files, implode(', ', $targets));
						}

						$errors[] = RuleErrorBuilder::message(sprintf(
							'Variable $%s declared as output by the file header expects %s, %s given %s, %s.',
							$name,
							$declaredType->describe($verbosity),
							$givenType->describe($verbosity),
							$stop,
							$by,
						))
							->identifier($identifier)
							->tip($targets === null || $targets === []
								? $tip
								: sprintf('%s The line of the write is in the included %s.', $tip, $files))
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
	 * Whether the enclosing tries catch what is thrown, as PHPStan decides a catch: a class that accepts the thrown type
	 * catches it, one that accepts a part of it catches that part, the rest goes on to the next try out.
	 *
	 * @param list<list<string>> $tries
	 */
	private function isCaught(array $tries, string $thrown): bool
	{
		$rest = $this->descriptions->resolve($thrown);
		foreach ($tries as $classes) {
			foreach ($classes as $class) {
				$catch = new ObjectType($class);
				if ($catch->isSuperTypeOf($rest)->yes()) {
					return true;
				}

				$rest = TypeCombinator::remove($rest, $catch);
			}
		}

		return $rest instanceof NeverType;
	}

	/**
	 * The writes reaching the stopping point whose assigned type still carries what the declaration does not accept;
	 * without the reaching writes (a loop PHPStan generalised them in), the writes before it in the source.
	 *
	 * @param list<array{int, int, Type, list<string>|null}> $writes
	 * @param list<int>|null $reaching
	 * @return array<int, list<string>|null> the lines, each with the included files that write there (null: an include
	 *     the package cannot follow)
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
		foreach ($writes as [$line, $writePosition, $assigned, $targets]) {
			if (
				($reaching !== null ? !in_array($writePosition, $reaching, true) : $writePosition >= $position)
				|| $declaredType->isSuperTypeOf($assigned)->yes()
				|| TypeCombinator::intersect($assigned, $beyondType) instanceof NeverType
			) {
				continue;
			}

			$lines[$line] = $targets !== null ? [...$lines[$line] ?? [], ...$targets] : null;
		}

		return $lines;
	}

}
