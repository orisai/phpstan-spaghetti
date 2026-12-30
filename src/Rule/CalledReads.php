<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Rule;

use OriPhpstan\Spaghetti\Seam\Effects\NamedGlobals;
use OriPhpstan\Spaghetti\Seam\Effects\ScriptTypes;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use OriPhpstan\Spaghetti\Summary\TypeDescriptions;
use OriPhpstan\Spaghetti\Typing\DefinedGlobals;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\Scope;
use PHPStan\Type\Type;
use function array_pop;
use function in_array;

/**
 * The variables of a file the functions it calls, or a file it includes does, may use as globals.
 *
 * @phpstan-type Opaque array{string, int, string|null, list<string>|null}
 */
final class CalledReads
{

	public const ByName = 0;

	public const Including = 1;

	public const UnknownCall = 2;

	private SummaryStore $store;

	private NamedGlobals $named;

	private ScriptTypes $types;

	private TypeDescriptions $descriptions;

	private DefinedGlobals $definedGlobals;

	public function __construct(
		SummaryStore $store,
		NamedGlobals $named,
		ScriptTypes $types,
		TypeDescriptions $descriptions,
		DefinedGlobals $definedGlobals
	)
	{
		$this->store = $store;
		$this->named = $named;
		$this->types = $types;
		$this->descriptions = $descriptions;
		$this->definedGlobals = $definedGlobals;
	}

	/**
	 * @param Scope&DependencyTracker $scope where the file starts
	 * @return array{array<string, true>, list<Opaque>} the names, the places that may use any: the file, how, what uses
	 *     it by name and the names that may be, null for any
	 */
	public function of(string $file, Scope $scope): array
	{
		if (!$this->definedGlobals->runsInGlobalScope($file, $scope)) {
			return [[], []];
		}

		$read = static function (string $file) use ($scope): void {
			$scope->trackFileDependency($file);
		};
		$names = [];
		$opaque = [];
		$seen = [$file => true];
		$left = [$file];
		$reach = $this->store->getIncludeReach();
		while ($left !== []) {
			$current = array_pop($left);
			[$named, $byName, $unknown] = $this->named->ofFile(
				$current,
				$this->types->classesOf($current, $scope, $this->entryOf($current)),
				$read,
			);
			$names += $named;
			foreach ($byName as [$where, $what, $of]) {
				$opaque[] = [$where, $what !== null ? self::ByName : self::Including, $what, $of];
			}

			if ($unknown) {
				$opaque[] = [$current, self::UnknownCall, null, null];
			}

			foreach ($reach->positionsIn($current) as $position) {
				[$targets, , $files] = $reach->at($current, $position) ?? [[], null, []];
				foreach ($files as $dependency) {
					if ($this->isFollowed($dependency)) {
						$read($dependency);
					}
				}

				foreach ($targets as $target) {
					if (!isset($seen[$target]) && $this->isFollowed($target)) {
						$seen[$target] = true;
						$left[] = $target;
					}
				}
			}
		}

		return [$names, $opaque];
	}

	/**
	 * @param list<Opaque> $places
	 * @return array{string, int, string|null}|null
	 */
	public static function firstOpaque(array $places, string $name): ?array
	{
		foreach ($places as [$file, $by, $what, $of]) {
			if ($of === null || in_array($name, $of, true)) {
				return [$file, $by, $what];
			}
		}

		return null;
	}

	private function isFollowed(string $file): bool
	{
		$foreign = $this->store->foreign($file);

		return $foreign === null || $foreign['notFollowed'] === null;
	}

	/**
	 * @return array<string, Type>
	 */
	private function entryOf(string $file): array
	{
		$summary = $this->store->get($file);
		$types = [];
		foreach ($summary !== null ? $summary->header + $summary->entry : [] as $name => [$description]) {
			$types[$name] = $this->descriptions->resolve($description);
		}

		return $types;
	}

}
