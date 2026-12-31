<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Rule;

use OriPhpstan\Spaghetti\Seam\EditedFile;
use OriPhpstan\Spaghetti\Seam\Effects\Dependencies;
use OriPhpstan\Spaghetti\Seam\Effects\NamedGlobals;
use OriPhpstan\Spaghetti\Seam\Effects\ScriptTypes;
use OriPhpstan\Spaghetti\Seam\Effects\UnseenCalls;
use OriPhpstan\Spaghetti\Summary\EntryTypes;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use OriPhpstan\Spaghetti\Typing\DefinedGlobals;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\Scope;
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

	/** The kinds of UnseenCalls. */
	public const UnknownCall = UnseenCalls::Unknown;

	public const UnknownInBody = UnseenCalls::UnknownInBody;

	public const TooDeep = UnseenCalls::TooDeep;

	public const Converted = UnseenCalls::Converted;

	private SummaryStore $store;

	private NamedGlobals $named;

	private ScriptTypes $types;

	private UnseenCalls $unseen;

	private EntryTypes $entries;

	private DefinedGlobals $definedGlobals;

	private EditedFile $editedFile;

	public function __construct(
		SummaryStore $store,
		NamedGlobals $named,
		ScriptTypes $types,
		UnseenCalls $unseen,
		EntryTypes $entries,
		DefinedGlobals $definedGlobals,
		EditedFile $editedFile
	)
	{
		$this->store = $store;
		$this->named = $named;
		$this->types = $types;
		$this->unseen = $unseen;
		$this->entries = $entries;
		$this->definedGlobals = $definedGlobals;
		$this->editedFile = $editedFile;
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

		$read = Dependencies::tracked($scope);
		$names = [];
		$opaque = [];
		$seen = [$file => true];
		$left = [$file];
		$reach = $this->store->getIncludeReach();
		while ($left !== []) {
			$current = array_pop($left);
			$classesOf = $this->types->classesOf($current, $scope, $this->entries->of($current));
			[$named, $byName] = $this->named->ofFile($current, $classesOf, $read);
			$names += $named;
			foreach ($byName as [$where, $what, $of]) {
				$opaque[] = [$this->editedFile->toProject(
					$where,
				), $what !== null ? self::ByName : self::Including, $what, $of];
			}

			foreach ($this->unseen->ofFile($current, $classesOf, $read) as [$where, $kind]) {
				// What a body includes is among the uses by name.
				if ($kind !== UnseenCalls::Included) {
					$opaque[] = [$this->editedFile->toProject($where), $kind, null, null];
				}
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

}
