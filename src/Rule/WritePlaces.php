<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Rule;

use OriPhpstan\Spaghetti\Summary\SummaryStore;
use OriPhpstan\Spaghetti\Summary\SummaryValueExtension;
use OriPhpstan\Spaghetti\Summary\TypeDescriptions;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\Scope;
use PHPStan\Type\MixedType;
use PHPStan\Type\NeverType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use function array_keys;
use function array_slice;
use function count;
use function implode;
use function sprintf;
use function strlen;
use function strpos;
use function substr;

/**
 * The files where an include writes a variable of the including file's header, for a message.
 *
 * @phpstan-type Places list<array{list<string>, bool, string|null}>
 */
final class WritePlaces
{

	private const Hops = 3;

	private const Listed = 3;

	private SummaryStore $store;

	private TypeDescriptions $descriptions;

	private string $currentWorkingDirectory;

	public function __construct(SummaryStore $store, TypeDescriptions $descriptions, string $currentWorkingDirectory)
	{
		$this->store = $store;
		$this->descriptions = $descriptions;
		$this->currentWorkingDirectory = $currentWorkingDirectory;
	}

	/**
	 * Where the targets write the variable: the last writes a target keeps, followed into the files an include there
	 * runs, at most three includes deep.
	 *
	 * @param list<string> $targets
	 * @param Scope&DependencyTracker $scope
	 * @return list<array{list<string>, bool, string|null}> each write as its file and the files whose includes run it (the
	 *     nearest first), whether it goes deeper (past three includes, or back into a file already followed) and the
	 *     type it assigns (null: not decided, also for a target that keeps no write: a by-reference argument, a write by
	 *     name)
	 */
	public function of(string $name, array $targets, Scope $scope): array
	{
		$places = [];
		foreach ($targets as $target) {
			$this->descend($name, $target, [], [], $scope, $places);
		}

		return $places;
	}

	/**
	 * @param list<string> $through
	 * @param array<string, true> $followed
	 * @param Scope&DependencyTracker $scope
	 * @param list<array{list<string>, bool, string|null}> $places
	 */
	private function descend(
		string $name,
		string $file,
		array $through,
		array $followed,
		Scope $scope,
		array &$places
	): void
	{
		$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::headerKey($file));
		$known = $this->store->get($file)->lastWrites[$name] ?? [];
		$relative = $this->relative($file);
		if ($known === []) {
			$places[] = [[$relative, ...$through], false, null];

			return;
		}

		$followed[$file] = true;
		$here = [$relative, ...$through];
		foreach ($known as [$included, $type]) {
			if ($included === []) {
				$places[] = [$here, false, $type];

				continue;
			}

			$deeper = count($through) === self::Hops;
			foreach ($included as $inner) {
				$deeper = $deeper || isset($followed[$inner]);
			}

			if ($deeper) {
				$places[] = [$here, true, null];

				continue;
			}

			foreach ($included as $inner) {
				$this->descend($name, $inner, $here, $followed, $scope, $places);
			}
		}
	}

	public function relative(string $file): string
	{
		$base = $this->currentWorkingDirectory . '/';

		return strpos($file, $base) === 0 ? substr($file, strlen($base)) : $file;
	}

	/**
	 * The writes of the targets whose assigned type carries what the declaration does not accept; those whose type is
	 * not decided only when no decided one explains it, all of them when none does.
	 *
	 * @param Places $places
	 * @return Places
	 */
	public function explaining(array $places, Type $declared, Type $beyond): array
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
	 * "included file inner.php, through outer.php": at most three files, each with the files whose includes run it from
	 * the includer's target.
	 *
	 * @param Places $places
	 */
	public static function describe(array $places): string
	{
		$files = [];
		$parts = [];
		foreach ($places as [$chain, $deeper]) {
			$part = $chain[0] . ($deeper ? ' … and deeper' : '');
			foreach (array_slice($chain, 1) as $includer) {
				$part .= ', through ' . $includer;
			}

			$files[$chain[0]] = true;
			$parts[$part] = true;
		}

		$more = count($parts) - self::Listed;

		return sprintf(
			'included %s %s%s',
			count($files) === 1 ? 'file' : 'files',
			implode(', ', array_slice(array_keys($parts), 0, self::Listed)),
			$more > 0 ? sprintf(' and %d more', $more) : '',
		);
	}

}
