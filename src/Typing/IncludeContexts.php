<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Typing;

use OriPhpstan\Spaghetti\Includes\SiteFile;
use OriPhpstan\Spaghetti\Summary\FileSummary;
use OriPhpstan\Spaghetti\Summary\ScopeVariables;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use OriPhpstan\Spaghetti\Summary\SummaryValueExtension;
use OriPhpstan\Spaghetti\Summary\TypeDescriptions;
use PhpParser\Node\Expr\Include_;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\Scope;
use function ksort;
use function serialize;
use function sha1;

/**
 * The included file's exit and value for the variables an include site passes: its context.
 *
 * @phpstan-import-type Variables from FileSummary
 * @phpstan-import-type Result from FileSummary
 */
final class IncludeContexts
{

	private SummaryStore $store;

	private TypeDescriptions $descriptions;

	/** @var array<string, array<string, array{Variables, string}>> */
	private array $atSites = [];

	private int $misses = 0;

	public function __construct(SummaryStore $store, TypeDescriptions $descriptions)
	{
		$this->store = $store;
		$this->descriptions = $descriptions;
	}

	/**
	 * At the include expression, with the scope before it.
	 *
	 * @param Scope&DependencyTracker $scope
	 * @return Result|null
	 */
	public function at(Include_ $include, string $target, Scope $scope): ?array
	{
		$context = $this->derive($target, $scope);
		$this->atSites[self::siteKey(SiteFile::of($scope), $include)][$target] = $context;

		return $this->result($target, $context[0], $context[1], $scope);
	}

	/**
	 * After the include statement: the context of the include expression just evaluated there.
	 *
	 * @param Scope&DependencyTracker $scope
	 * @return Result|null
	 */
	public function after(Include_ $include, string $target, Scope $scope): ?array
	{
		$context = $this->atSites[self::siteKey(SiteFile::of($scope), $include)][$target]
			?? $this->derive($target, $scope);

		return $this->result($target, $context[0], $context[1], $scope);
	}

	public function getMisses(): int
	{
		return $this->misses;
	}

	/**
	 * @return array{Variables, string}
	 */
	public function derive(string $target, Scope $scope): array
	{
		$entry = [];
		$variables = ScopeVariables::readable(
			ScopeVariables::of($scope, $this->store->getOnceTargets()),
			$this->store->readsOf($target),
		);
		foreach ($variables as $name => [$type, $certain]) {
			$entry[$name] = [$this->descriptions->describe($type), $certain];
		}

		ksort($entry);

		return [$entry, sha1(serialize($entry))];
	}

	/**
	 * @param Variables $entry
	 * @param Scope&DependencyTracker $scope
	 * @return Result|null
	 */
	private function result(string $target, array $entry, string $context, Scope $scope): ?array
	{
		if ($this->store->isBuilding()) {
			return $this->store->resolveContext($target, $entry, $context);
		}

		$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::exitKey($target, $context));
		$summary = $this->store->get($target);
		if ($summary === null) {
			return $this->store->foreignResult($target);
		}

		if (isset($summary->contexts[$context])) {
			return $summary->contexts[$context];
		}

		$this->misses++;

		return [
			'exit' => $summary->exit,
			'includeType' => $summary->includeType,
			'requires' => $summary->requires,
			'ends' => $summary->ends,
		];
	}

	private static function siteKey(string $file, Include_ $include): string
	{
		return $file . ':' . $include->getStartFilePos() . ':' . $include->getEndFilePos();
	}

}
