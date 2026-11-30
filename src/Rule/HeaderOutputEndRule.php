<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Rule;

use OriPhpstan\Spaghetti\Summary\TypeDescriptions;
use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Node\CollectedDataNode;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\MixedType;
use PHPStan\Type\NeverType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\VerbosityLevel;
use function array_key_exists;
use function array_shift;
use function array_slice;
use function count;
use function implode;
use function in_array;
use function is_array;
use function serialize;
use function sprintf;
use function usort;

/**
 * What HeaderOutputEndCollector found where an included file goes back to its includer (the end, a return, a throw no
 * top-level try catches): a wrong type at the writes that give it, otherwise at that point.
 *
 * @phpstan-type Places list<array{list<array{string, int}>, bool, string|null}>
 *
 * @implements Rule<CollectedDataNode>
 */
final class HeaderOutputEndRule implements Rule
{

	private const Listed = 3;

	private const Bound = '&';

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
				$writes[$file][$name][] = [$line, $position, $this->descriptions->resolve($description), ''];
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
						$errors[] = RuleErrorBuilder::message($message)
							->identifier($identifier)
							->tip($tip)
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
							$by = 'written by ' . $this->writtenBy($targets);
						}

						$error = RuleErrorBuilder::message(sprintf(
							'Variable $%s declared as output by the file header expects %s, %s given %s, %s.',
							$name,
							$declaredType->describe($verbosity),
							$givenType->describe($verbosity),
							$stop,
							$by,
						))
							->identifier($identifier)
							->tip($tip);
						if ($unfollowed !== []) {
							$error->addTip(self::unfollowed($unfollowed));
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
	 * @param list<int> $lines
	 */
	private static function unfollowed(array $lines): string
	{
		return count($lines) === 1
			? sprintf('An include the package cannot follow on line %d may also have written it.', $lines[0])
			: sprintf(
				'Includes the package cannot follow on lines %s may also have written it.',
				implode(', ', $lines),
			);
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
	 * without the reaching writes (a stopping point the top level's flow does not know), the writes before it in the
	 * source.
	 *
	 * @param list<array{int, int, Type, Places|''|'&'|null}> $writes
	 * @param list<int>|null $reaching
	 * @return array<int, Places|''|'&'|null> the lines, each with where an include there writes ('' for the write itself,
	 *     '&' for a binding, null for an include the package cannot follow)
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
				$lines[$line] = is_array($targets) ? $this->explaining($targets, $declaredType, $beyondType) : $targets;
			}
		}

		return $lines;
	}

	/**
	 * The lines of the targets whose assigned type carries what the declaration does not accept; the lines whose type is
	 * not decided only when no decided line explains it, all of them when none does.
	 *
	 * @param Places $places
	 * @return Places
	 */
	private function explaining(array $places, Type $declared, Type $beyond): array
	{
		$decided = [];
		$undecided = [];
		foreach ($places as $place) {
			$type = $place[2] !== null ? $this->descriptions->resolve($place[2]) : null;
			if ($type === null || $type->isSuperTypeOf(new MixedType())->yes()) {
				$undecided[] = $place;
			} elseif (
				!$declared->isSuperTypeOf($type)->yes()
				&& !TypeCombinator::intersect($type, $beyond) instanceof NeverType
			) {
				$decided[] = $place;
			}
		}

		if ($decided !== []) {
			return $decided;
		}

		return $undecided !== [] ? $undecided : $places;
	}

	/**
	 * "included file inner.php on line 2, through outer.php on line 2": the files with their lines, at most three in all,
	 * each with the include lines that run it from the includer's target.
	 *
	 * @param Places $places
	 */
	private function writtenBy(array $places): string
	{
		$files = [];
		$groups = [];
		$listed = 0;
		$more = 0;
		foreach ($places as [$chain, $deeper]) {
			[$file, $line] = $chain[0];
			$files[$file] = true;
			if ($listed === self::Listed) {
				$more++;

				continue;
			}

			$listed++;
			$through = array_slice($chain, 1);
			$key = serialize([$file, $deeper, $through]);
			$groups[$key] ??= [$file, $deeper, $through, []];
			if ($line !== 0) {
				$groups[$key][3][] = $line;
			}
		}

		$parts = [];
		foreach ($groups as [$file, $deeper, $through, $lines]) {
			$part = $lines === []
				? $file
				: sprintf('%s on %s %s', $file, count($lines) === 1 ? 'line' : 'lines', implode(', ', $lines));
			if ($deeper) {
				$part .= ' … and deeper';
			}

			foreach ($through as [$includer, $line]) {
				$part .= sprintf(', through %s on line %d', $includer, $line);
			}

			$parts[] = $part;
		}

		return sprintf(
			'included %s %s%s',
			count($files) === 1 ? 'file' : 'files',
			implode(', ', $parts),
			$more > 0 ? sprintf(' and %d more', $more) : '',
		);
	}

}
