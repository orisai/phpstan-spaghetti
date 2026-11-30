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
use function array_map;
use function strlen;
use function strpos;
use function substr;

/**
 * Every include at the top level of an included file whose targets write one of its outputs: the name, the line and
 * position of the include, the type the targets leave and where they write it (null for an include the package cannot
 * follow, which may write every output).
 *
 * @implements Collector<Stmt, list<array{string, int, int, string, list<array{string, int, list<string>, string|null}>|null}>>
 */
final class HeaderOutputIncludeCollector implements Collector
{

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
	 * @return list<array{string, int, int, string, list<array{string, int, list<string>, string|null}>|null}>|null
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
				$targets !== null ? $this->places($name, $targets) : null,
			];
		}

		return $writes !== [] ? $writes : null;
	}

	/**
	 * Where the targets write the variable: each line a target keeps of its last writes, with the files an include there
	 * runs and the type the line assigns (null: not decided); a target that keeps no line (a by-reference argument, a
	 * write by name) without one (0).
	 *
	 * @param list<string> $targets
	 * @return list<array{string, int, list<string>, string|null}>
	 */
	private function places(string $name, array $targets): array
	{
		$places = [];
		foreach ($targets as $target) {
			$known = $this->store->get($target)->writeLines[$name] ?? [];
			if ($known === []) {
				$places[] = [$this->relative($target), 0, [], null];

				continue;
			}

			foreach ($known as [$line, $included, $type]) {
				$places[] = [
					$this->relative($target),
					$line,
					array_map(fn (string $file): string => $this->relative($file), $included),
					$type,
				];
			}
		}

		return $places;
	}

	private function relative(string $file): string
	{
		$base = $this->currentWorkingDirectory . '/';

		return strpos($file, $base) === 0 ? substr($file, strlen($base)) : $file;
	}

}
