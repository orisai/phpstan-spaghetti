<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Rule;

use OriPhpstan\Spaghetti\Seam\SentText;
use OriPhpstan\Spaghetti\Summary\TypeDescriptions;
use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Node\CollectedDataNode;
use PHPStan\Rules\Rule;
use PHPStan\Type\MixedType;
use PHPStan\Type\NeverType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\VerbosityLevel;
use function array_key_exists;
use function array_shift;
use function in_array;
use function is_array;
use function sprintf;
use function usort;

/**
 * What HeaderOutputEndCollector found where an included file goes back to its includer (the end, a return, a throw no
 * top-level try catches): a wrong type at the writes that give it, otherwise at that point.
 *
 * @phpstan-import-type Places from WritePlaces
 *
 * @implements Rule<CollectedDataNode>
 */
final class HeaderOutputEndRule implements Rule
{

	private const Bound = '&';

	private TypeDescriptions $descriptions;

	private WritePlaces $places;

	public function __construct(TypeDescriptions $descriptions, WritePlaces $places)
	{
		$this->places = $places;
		$this->descriptions = $descriptions;
	}

	public function getNodeType(): string
	{
		return CollectedDataNode::class;
	}

	public function processNode(Node $node, Scope $scope): array
	{
		$writes = [];
		foreach (SentText::decode($node->get(HeaderOutputAssignCollector::class)) as $file => $assignments) {
			foreach ($assignments as [$name, $line, $position, $description]) {
				$writes[$file][$name][] = [$line, $position, $this->descriptions->resolve($description), ''];
			}
		}

		foreach (SentText::decode($node->get(HeaderOutputIncludeCollector::class)) as $file => $lists) {
			foreach ($lists as $includes) {
				foreach ($includes as [$name, $line, $position, $description, $targets]) {
					$writes[$file][$name][] = [$line, $position, $this->descriptions->resolve($description), $targets];
				}
			}
		}

		$caught = [];
		foreach (SentText::decode($node->get(HeaderOutputCaughtCollector::class)) as $file => $lists) {
			foreach ($lists as $throws) {
				foreach ($throws as [$position, $tries]) {
					$caught[$file][$position] = $tries;
				}
			}
		}

		$errors = [];
		$reported = [];
		$stops = [];
		foreach (SentText::decode($node->get(HeaderOutputEndCollector::class)) as $file => $lists) {
			foreach ($lists as $ends) {
				foreach ($ends as $findings) {
					$stops[$file][] = $findings;
				}
			}
		}

		foreach ($stops as $file => $ends) {
			// In the order of the file: a write is reported with the first stopping point it reaches.
			usort($ends, static fn (array $a, array $b): int => $a[0][6] <=> $b[0][6]);
			foreach ($ends as $findings) {
				foreach ($findings as $finding) {
					[
						$identifier, $message, $tip, $line, $name, $beyond, $position,
						$stop, $declared, $given, $reaching, $thrown, $bindings,
					] = $finding;
					if ($thrown !== null && $this->isCaught($caught[$file][$position] ?? [], $thrown)) {
						continue;
					}

					$writeLines = $beyond !== null
						? $this->offendingWrites(
							self::withBindings($writes[$file][$name] ?? [], $bindings),
							$position,
							$reaching,
							$declared,
							$beyond,
						)
						: [];
					if ($writeLines === []) {
						$errors[] = Findings::message($message)
							->identifier($identifier)
							->tip(SentText::readable($tip))
							->file($file)
							->line($line)
							->build();

						continue;
					}

					// An include the package cannot follow is named in the tip of the writes that give the type; alone, at its line.
					$unfollowed = [];
					foreach ($writeLines as $writeLine => $targets) {
						if ($targets === null) {
							$unfollowed[] = $writeLine;
							unset($writeLines[$writeLine]);
						}
					}

					if ($writeLines === []) {
						$writeLines = [(int) array_shift($unfollowed) => null];
					}

					$declaredType = $this->descriptions->resolve($declared);
					$givenType = $this->descriptions->resolve($given);
					$verbosity = VerbosityLevel::getRecommendedLevelByType($declaredType, $givenType);
					foreach ($writeLines as $writeLine => $targets) {
						if (isset($reported[$file][$name][$writeLine])) {
							continue;
						}

						$reported[$file][$name][$writeLine] = true;
						if ($targets === null) {
							$by = 'possibly written by an include the package cannot follow';
						} elseif ($targets === '') {
							$by = 'written here';
						} elseif ($targets === self::Bound) {
							$by = 'bound here';
						} else {
							$by = 'written by ' . WritePlaces::describe($targets);
						}

						$error = Findings::message(sprintf(
							'Variable $%s declared as output by the file header expects %s, %s given %s, %s.',
							$name,
							$declaredType->describe($verbosity),
							$givenType->describe($verbosity),
							$stop,
							$by,
						))
							->identifier($identifier)
							->tip(SentText::readable($tip));
						if ($unfollowed !== []) {
							$error->addTip('An include the package cannot follow may also have written it.');
						}

						$errors[] = $error->file($file)->line($writeLine)->build();
					}
				}
			}
		}

		return $errors;
	}

	/**
	 * A binding that reaches the stopping point (`=&`, `static`, `global`) is a write with no type of its own: whatever is
	 * written through what it binds may be the value.
	 *
	 * @param list<array{int, int, Type, Places|''|'&'|null}> $writes
	 * @param list<array{int, int}> $bindings
	 * @return list<array{int, int, Type, Places|''|'&'|null}>
	 */
	private static function withBindings(array $writes, array $bindings): array
	{
		$typed = [];
		foreach ($writes as [, $position]) {
			$typed[$position] = true;
		}

		foreach ($bindings as [$line, $position]) {
			if (!isset($typed[$position])) {
				$writes[] = [$line, $position, new MixedType(), self::Bound];
				$typed[$position] = true;
			}
		}

		return $writes;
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
	 * The writes reaching the stopping point whose assigned type still carries what the declaration does not accept.
	 *
	 * @param list<array{int, int, Type, Places|''|'&'|null}> $writes
	 * @param list<int>|null $reaching the positions of the reaching writes; null for a stopping point the top level's
	 *     flow does not know: the writes before it in the source
	 * @return array<int, Places|''|'&'|null> the lines, each with the files where an include there writes ('' for the
	 *     write itself, '&' for a binding, null for an include the package cannot follow)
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

			if (!array_key_exists($line, $lines)) {
				$lines[$line] = is_array($targets)
					? $this->places->explaining(
						$targets,
						$declaredType,
						$beyondType,
					)
					: $targets;
			}
		}

		return $lines;
	}

}
