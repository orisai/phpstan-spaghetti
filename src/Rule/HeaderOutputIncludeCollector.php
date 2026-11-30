<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Rule;

use OriPhpstan\Spaghetti\Summary\SummaryStore;
use OriPhpstan\Spaghetti\Summary\SummaryValueExtension;
use OriPhpstan\Spaghetti\Summary\TypeDescriptions;
use OriPhpstan\Spaghetti\Typing\OutputWriters;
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
use function count;
use function strlen;
use function strpos;
use function substr;

/**
 * Every include at the top level of an included file whose targets write one of its outputs: the name, the line and
 * position of the include, the type the targets leave and where they write it (null for an include the package cannot
 * follow, which may write every output).
 *
 * @implements Collector<Stmt, list<array{string, int, int, string, list<array{list<array{string, int}>, bool, string|null}>|null}>>
 */
final class HeaderOutputIncludeCollector implements Collector
{

	private const Hops = 3;

	private SummaryStore $store;

	private SeedEffects $effects;

	private TypeDescriptions $descriptions;

	private string $currentWorkingDirectory;

	public function __construct(
		SummaryStore $store,
		SeedEffects $effects,
		TypeDescriptions $descriptions,
		string $currentWorkingDirectory
	)
	{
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
	 * @return list<array{string, int, int, string, list<array{list<array{string, int}>, bool, string|null}>|null}>|null
	 */
	public function processNode(Node $node, Scope $scope): ?array
	{
		if (!$node instanceof SeedStatement || $node->seed !== Seed::Leave) {
			return null;
		}

		$include = $node->getAttribute(SeedVisitor::IncludeAttribute);
		if (!$include instanceof Include_ || $include->getAttribute(OutputWriters::IncludeAttribute) === null) {
			return null;
		}

		$file = $scope->getFile();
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

		return $writes !== [] ? $writes : null;
	}

	/**
	 * Where the targets write the variable: each line a target keeps of its last writes, followed into the files an
	 * include there runs, at most three includes deep (then marked as going deeper, as is an include back into a file
	 * already followed), with the include lines it went through (the nearest first) and the type the line assigns
	 * (null: not decided); a target that keeps no line (a by-reference argument, a write by name) without one (0).
	 *
	 * @param list<string> $targets
	 * @param Scope&DependencyTracker $scope
	 * @return list<array{list<array{string, int}>, bool, string|null}>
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
	 * @param list<array{string, int}> $through
	 * @param array<string, true> $followed
	 * @param Scope&DependencyTracker $scope
	 * @param list<array{list<array{string, int}>, bool, string|null}> $places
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
		$known = $this->store->get($file)->writeLines[$name] ?? [];
		$relative = $this->relative($file);
		if ($known === []) {
			$places[] = [[[$relative, 0], ...$through], false, null];

			return;
		}

		$followed[$file] = true;
		foreach ($known as [$line, $included, $type]) {
			$here = [[$relative, $line], ...$through];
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
