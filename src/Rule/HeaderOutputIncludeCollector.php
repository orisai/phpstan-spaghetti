<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Rule;

use OriPhpstan\Spaghetti\Includes\SiteFile;
use OriPhpstan\Spaghetti\Seam\SentText;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use OriPhpstan\Spaghetti\Summary\SummaryValueExtension;
use OriPhpstan\Spaghetti\Summary\TypeDescriptions;
use OriPhpstan\Spaghetti\Typing\Seed;
use OriPhpstan\Spaghetti\Typing\SeedEffects;
use OriPhpstan\Spaghetti\Typing\SeedStatement;
use OriPhpstan\Spaghetti\Typing\SeedVisitor;
use PhpParser\Node;
use PhpParser\Node\Expr\Include_;
use PhpParser\Node\Stmt;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;
use function array_keys;
use function assert;
use function count;
use function strlen;
use function strpos;
use function substr;

/**
 * Every include at the top level of an included file whose targets write one of its outputs.
 *
 * @implements Collector<Stmt, list<array{string, int, int, string, list<array{list<string>, bool, string|null}>|null}>>
 */
final class HeaderOutputIncludeCollector implements Collector
{

	private const Hops = 3;

	private SummaryStore $store;

	private SeedEffects $effects;

	private TypeDescriptions $descriptions;

	private string $currentWorkingDirectory;

	private SiteFile $siteFile;

	public function __construct(
		SummaryStore $store,
		SeedEffects $effects,
		TypeDescriptions $descriptions,
		string $currentWorkingDirectory,
		SiteFile $siteFile
	)
	{
		$this->siteFile = $siteFile;
		$this->store = $store;
		$this->effects = $effects;
		$this->descriptions = $descriptions;
		$this->currentWorkingDirectory = $currentWorkingDirectory;
	}

	public function getNodeType(): string
	{
		return Stmt::class;
	}

	/**
	 * @param Scope&DependencyTracker $scope
	 * @return list<array{string, int, int, string, list<array{list<string>, bool, string|null}>|null}>|null
	 *     per output the name, the line and position of the include, the type the targets leave and where they write it
	 *     (null for an include the package cannot follow, which may write every output)
	 */
	public function processNode(Node $node, Scope $scope): ?array
	{
		if (!$node instanceof SeedStatement || $node->seed !== Seed::Leave) {
			return null;
		}

		$include = $node->getAttribute(SeedVisitor::IncludeAttribute);
		assert($include instanceof Include_);

		$file = $this->siteFile->of($scope);
		$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::headerKey($file));
		$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::entryKey($file));
		$summary = $this->store->get($file);
		if ($summary === null || !$summary->included || $summary->outputs === []) {
			return null;
		}

		$writes = [];
		foreach ($this->effects->includeWrites(
			$include,
			array_keys($summary->outputs),
			$scope,
		) as $name => [, $type, $targets]) {
			if ($type === null) {
				continue;
			}

			$writes[] = [
				$name,
				$include->getStartLine(),
				$include->getStartFilePos(),
				$this->descriptions->describe($type),
				$targets !== null ? $this->places($name, $targets, $scope) : null,
			];
		}

		return $writes !== [] ? SentText::encode($writes) : null;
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
	private function places(string $name, array $targets, Scope $scope): array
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

	private function relative(string $file): string
	{
		$base = $this->currentWorkingDirectory . '/';

		return strpos($file, $base) === 0 ? substr($file, strlen($base)) : $file;
	}

}
