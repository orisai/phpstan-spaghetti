<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Summary;

use OriPhpstan\Spaghetti\Includes\ConstantTable;
use OriPhpstan\Spaghetti\Includes\ConstantTableBuilder;
use OriPhpstan\Spaghetti\Includes\IncludeGraph;
use OriPhpstan\Spaghetti\Includes\IncludeGraphBuilder;
use OriPhpstan\Spaghetti\Includes\IncludePathResolver;
use OriPhpstan\Spaghetti\Includes\SourceFiles;
use OriPhpstan\Spaghetti\Typing\OnceFlags;
use OriPhpstan\Spaghetti\Typing\Seed;
use OriPhpstan\Spaghetti\Typing\SeedVisitor;
use PhpParser\Node;
use PhpParser\Node\Expr\Include_;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Return_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PHPStan\Analyser\NodeScopeResolver;
use PHPStan\Analyser\Scope;
use PHPStan\Analyser\ScopeContext;
use PHPStan\Analyser\ScopeFactory;
use PHPStan\Type\Constant\ConstantIntegerType;
use PHPStan\Type\NullType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use function array_diff;
use function array_key_exists;
use function array_keys;
use function array_reverse;
use function array_sum;
use function array_values;
use function count;
use function in_array;
use function max;
use function serialize;
use function sha1;
use function sort;

/**
 * @phpstan-type TypedVariables array<string, array{Type, bool}>
 * @phpstan-import-type Variables from FileSummary
 * @phpstan-import-type Exit from FileSummary
 * @phpstan-import-type Site from FileSummary
 */
final class SummaryBuilder
{

	private const MaxSweeps = 16;

	private IncludeGraphBuilder $graphBuilder;

	private IncludePathResolver $pathResolver;

	private SourceFiles $sources;

	private NodeScopeResolver $nodeScopeResolver;

	private ScopeFactory $scopeFactory;

	private TypeDescriptions $descriptions;

	/** @var list<string> */
	private array $onceTargets = [];

	private ConstantTableBuilder $constantTableBuilder;

	private ConstantTable $constants;

	/** @var array{sweeps: int, walks: int, maxWalksOfAFile: int, parses: int} */
	private array $statistics = ['sweeps' => 0, 'walks' => 0, 'maxWalksOfAFile' => 0, 'parses' => 0];

	public function __construct(
		IncludeGraphBuilder $graphBuilder,
		IncludePathResolver $pathResolver,
		SourceFiles $sources,
		NodeScopeResolver $nodeScopeResolver,
		ScopeFactory $scopeFactory,
		TypeDescriptions $descriptions,
		ConstantTableBuilder $constantTableBuilder,
		ConstantTable $constants
	)
	{
		$this->constantTableBuilder = $constantTableBuilder;
		$this->constants = $constants;
		$this->graphBuilder = $graphBuilder;
		$this->pathResolver = $pathResolver;
		$this->sources = $sources;
		$this->nodeScopeResolver = $nodeScopeResolver;
		$this->scopeFactory = $scopeFactory;
		$this->descriptions = $descriptions;
	}

	/**
	 * @return array{sweeps: int, walks: int, maxWalksOfAFile: int, parses: int}
	 */
	public function getStatistics(): array
	{
		return $this->statistics;
	}

	/**
	 * @param list<string> $files
	 */
	public function build(array $files, SummaryStore $store): void
	{
		$this->constantTableBuilder->build($files, $this->pathResolver, $this->constants);
		$graph = $this->graphBuilder->build($files);
		$store->putGraph($graph->getNoOpSites(), $graph->getCycleSites(), $graph->getOnceTargets());
		$this->onceTargets = $graph->getOnceTargets();
		$order = [];
		foreach ($graph->getOrder() as $file) {
			if ($graph->isIncludeOnly($file) || $graph->getSitesIn($file) !== []) {
				$order[] = $file;
			}
		}

		$asts = [];
		$scripts = [];
		$finder = new NodeFinder();
		foreach ($order as $file) {
			$asts[$file] = $this->sources->parse($file);

			$scripts[$file] = $finder->findFirst(
				$asts[$file],
				static fn (Node $node): bool => self::isMarker($node, Seed::End),
			) !== null;
		}

		$reads = $this->readSets($graph, $order, $asts);
		$demands = $this->demandSets($graph, $order, $reads);
		$noOpSites = $graph->getNoOpSites();
		/** @var array<string, array<string, list<array{string, int, TypedVariables}>>> $records */
		$records = [];
		$inputs = [];
		$consumed = [];
		$unsettled = [];
		$this->statistics = ['sweeps' => 0, 'walks' => 0, 'maxWalksOfAFile' => 0, 'parses' => 0];
		$walks = [];
		// Included files first, so that an includer sees their exits; their entries come from the previous sweep.
		$reverse = array_reverse($order);
		for ($sweep = 1; ; $sweep++) {
			$walked = false;
			foreach ($reverse as $file) {
				$fileSites = [];
				foreach ($order as $includer) {
					foreach ($records[$file][$includer] ?? [] as $site) {
						$fileSites[] = $site;
					}
				}

				$entry = $graph->isIncludeOnly($file) ? $this->merge($fileSites) : [];
				$describedEntry = $this->describeVariables($entry);
				$digest = $this->inputsDigest($describedEntry, $consumed[$file] ?? [], $demands[$file], $store);
				if (($inputs[$file] ?? null) === $digest) {
					continue;
				}

				if ($sweep > self::MaxSweeps) {
					$unsettled[] = $file;

					continue;
				}

				$walked = true;
				$walks[$file] = ($walks[$file] ?? 0) + 1;
				$store->startReading();
				$targetSites = $this->walk(
					$file,
					$entry,
					$describedEntry,
					$fileSites,
					$asts[$file],
					$scripts[$file],
					$reads,
					$demands[$file],
					$noOpSites,
					$store,
				);
				$consumed[$file] = array_values(array_diff($store->stopReading(), [$file]));
				$inputs[$file] = $this->inputsDigest($describedEntry, $consumed[$file], $demands[$file], $store);
				foreach ($records as $target => $byIncluder) {
					if (isset($byIncluder[$file]) && !isset($targetSites[$target])) {
						unset($records[$target][$file]);
					}
				}

				foreach ($targetSites as $target => $sites) {
					$records[$target][$file] = $sites;
				}
			}

			if (!$walked || $sweep > self::MaxSweeps) {
				$this->statistics['sweeps'] = $sweep;

				break;
			}
		}

		$this->statistics['walks'] = array_sum($walks);
		$this->statistics['parses'] = $this->sources->getParseCount();
		$this->sources->release();
		$this->statistics['maxWalksOfAFile'] = $walks === [] ? 0 : max($walks);
		sort($unsettled);
		$store->putUnsettled($unsettled);
	}

	/**
	 * @param Variables $entry
	 * @param list<string> $consumed
	 * @param array<string, true>|null $demand
	 */
	private function inputsDigest(array $entry, array $consumed, ?array $demand, SummaryStore $store): string
	{
		$exits = [];
		foreach ($consumed as $file) {
			$summary = $store->get($file);
			$exits[$file] = $summary === null
				? null
				: [$summary->exit === null ? null : self::demanded($summary->exit, $demand), $summary->includeType];
		}

		return sha1(serialize([$entry, $exits]));
	}

	/**
	 * @template T
	 * @param array<string, T> $variables
	 * @param array<string, true>|null $demand
	 * @return array<string, T>
	 */
	private static function demanded(array $variables, ?array $demand): array
	{
		if ($demand === null) {
			return $variables;
		}

		$demanded = [];
		foreach ($variables as $name => $variable) {
			if (isset($demand[$name]) || OnceFlags::fileOf($name) !== null) {
				$demanded[$name] = $variable;
			}
		}

		return $demanded;
	}

	/**
	 * @param list<string> $order
	 * @param array<string, array<string, true>|null> $reads
	 * @return array<string, array<string, true>|null>
	 */
	private function demandSets(IncludeGraph $graph, array $order, array $reads): array
	{
		// After a file, what it may read and what its includers need from it afterwards matters.
		$demands = $reads;
		foreach ($order as $file) {
			foreach ($graph->getSitesOf($file) as $site) {
				if ($site->inFunction) {
					$demands[$file] = null;
				}
			}
		}

		do {
			$changed = false;
			foreach ($order as $file) {
				if ($demands[$file] === null) {
					continue;
				}

				foreach ($graph->getSitesOf($file) as $site) {
					if (!array_key_exists($site->file, $demands)) {
						continue;
					}

					$includer = $demands[$site->file];
					if ($includer === null) {
						$demands[$file] = null;
						$changed = true;

						continue 2;
					}

					$merged = $demands[$file] + $includer;
					if (count($merged) !== count($demands[$file])) {
						$demands[$file] = $merged;
						$changed = true;
					}
				}
			}
		} while ($changed);

		return $demands;
	}

	/**
	 * @param TypedVariables $entry
	 * @param Variables $describedEntry
	 * @param list<array{string, int, TypedVariables}> $fileSites
	 * @param array<Node> $nodes
	 * @param array<string, array<string, true>|null> $reads
	 * @param array<string, true>|null $demand
	 * @param array<string, true> $noOpSites
	 * @return array<string, list<array{string, int, TypedVariables}>>
	 */
	private function walk(
		string $file,
		array $entry,
		array $describedEntry,
		array $fileSites,
		array $nodes,
		bool $script,
		array $reads,
		?array $demand,
		array $noOpSites,
		SummaryStore $store
	): array
	{
		$previous = $store->get($file) ?? FileSummary::empty();
		$store->put($file, new FileSummary(
			$describedEntry,
			$previous->exit,
			$previous->includeType,
			$this->describeSites($fileSites),
		));

		$sites = [];
		$ends = [];
		$returns = [];
		$reachesEnd = false;
		[$written, $unset] = $this->writtenNames($nodes);
		$entered = false;
		$base = null;
		$this->nodeScopeResolver->processNodes(
			$nodes,
			$this->scopeFactory->create(ScopeContext::create($file)),
			function (
				Node $node,
				Scope $scope
			) use (
				$file,
				$noOpSites,
				$reads,
				$written,
				&$sites,
				&$ends,
				&$returns,
				&$reachesEnd,
				&$entered,
				&$base
			): void {
				if ($node instanceof Include_) {
					$targets = $this->pathResolver->resolve($node->expr, $file, $scope);
					if ($targets !== null) {
						$variables = $this->variables($scope);
						foreach ($targets as $target) {
							if (!isset($noOpSites[IncludeGraph::siteKey($file, $node->getStartLine(), $target)])) {
								$sites[$target][] = [$file, $node->getStartLine(), self::readable(
									$variables,
									array_key_exists($target, $reads) ? $reads[$target] : [],
								)];
							}
						}
					}

					return;
				}

				if ($scope->getFunction() !== null || $scope->isInAnonymousFunction()) {
					return;
				}

				if (self::isMarker($node, Seed::Enter)) {
					$entered = true;

					return;
				}

				// What the file sees after the header and the include sites' variables are applied.
				if (
					$entered
					&& $base === null
					&& $node instanceof Stmt
					&& $node->getAttribute(SeedVisitor::SyntheticAttribute) !== true
				) {
					$base = $this->variables($scope);
				}

				if ($node instanceof Return_) {
					$ends[] = $this->endVariables($scope, $written);
					$returns[] = $node->expr !== null ? $scope->getType($node->expr) : new NullType();

					return;
				}

				if (self::isMarker($node, Seed::End)) {
					$base ??= $this->variables($scope);
					$ends[] = $this->endVariables($scope, $written);
					$reachesEnd = true;
				}
			},
		);

		if (!$script) {
			$reachesEnd = true;
		}

		if ($reachesEnd) {
			$returns[] = new ConstantIntegerType(1);
		}

		$store->put($file, new FileSummary(
			$describedEntry,
			!$script ? [] : ($ends === [] ? null : self::demanded(
				$this->exit($base ?? $entry, $ends, $written, $unset),
				$demand,
			)),
			$returns === [] ? 'never' : $this->descriptions->describe(TypeCombinator::union(...$returns)),
			$this->describeSites($fileSites),
		));

		return $sites;
	}

	/**
	 * @param list<string> $order
	 * @param array<string, array<Node>> $asts
	 * @return array<string, array<string, true>|null>
	 */
	private function readSets(IncludeGraph $graph, array $order, array $asts): array
	{
		$reads = [];
		foreach ($order as $file) {
			$visitor = new ReadVariablesVisitor();
			$traverser = new NodeTraverser();
			$traverser->addVisitor($visitor);
			$traverser->traverse($asts[$file]);
			$reads[$file] = $visitor->all ? null : $visitor->names;
		}

		// What a file includes at its top level reads the file's variables too.
		do {
			$changed = false;
			foreach ($order as $file) {
				if ($reads[$file] === null) {
					continue;
				}

				foreach ($graph->getSitesIn($file) as $site) {
					if ($site->inFunction) {
						continue;
					}

					if ($site->targets === null) {
						$reads[$file] = null;
						$changed = true;

						continue 2;
					}

					foreach ($site->targets as $target) {
						if (!array_key_exists($target, $reads)) {
							continue;
						}

						if ($reads[$target] === null) {
							$reads[$file] = null;
							$changed = true;

							continue 3;
						}

						$merged = $reads[$file] + $reads[$target];
						if (count($merged) !== count($reads[$file])) {
							$reads[$file] = $merged;
							$changed = true;
						}
					}
				}
			}
		} while ($changed);

		return $reads;
	}

	/**
	 * @param TypedVariables $variables
	 * @param array<string, true>|null $reads
	 * @return TypedVariables
	 */
	private static function readable(array $variables, ?array $reads): array
	{
		if ($reads === null) {
			return $variables;
		}

		$readable = [];
		foreach ($variables as $name => $variable) {
			if (isset($reads[$name]) || $name === 'this' || OnceFlags::fileOf($name) !== null) {
				$readable[$name] = $variable;
			}
		}

		return $readable;
	}

	private static function isMarker(Node $node, string $method): bool
	{
		return $node instanceof StaticCall
			&& $node->getAttribute(SeedVisitor::SyntheticAttribute) === true
			&& $node->name instanceof Identifier
			&& $node->name->toString() === $method;
	}

	/**
	 * @return TypedVariables
	 */
	private function variables(Scope $scope): array
	{
		$variables = [];
		foreach ($scope->getDefinedVariables() as $name) {
			if (!in_array($name, Scope::SUPERGLOBAL_VARIABLES, true)) {
				$variables[$name] = [$scope->getVariableType($name), true];
			}
		}

		foreach ($scope->getMaybeDefinedVariables() as $name) {
			if (!in_array($name, Scope::SUPERGLOBAL_VARIABLES, true)) {
				$variables[$name] = [$scope->getVariableType($name), false];
			}
		}

		if ($scope->isInClass() && $scope->hasVariableType('this')->yes()) {
			$variables['this'] = [$scope->getVariableType('this'), true];
		}

		foreach ($this->onceTargets as $target) {
			$variables[OnceFlags::variableName($target)] = [$scope->getType(OnceFlags::expression($target)), true];
		}

		return $variables;
	}

	/**
	 * @param array<string, true> $written
	 * @return TypedVariables
	 */
	private function endVariables(Scope $scope, array $written): array
	{
		$variables = $this->variables($scope);
		foreach (Scope::SUPERGLOBAL_VARIABLES as $name) {
			if (isset($written[$name])) {
				$variables[$name] = [$scope->getVariableType($name), true];
			}
		}

		return $variables;
	}

	/**
	 * @param list<array{string, int, TypedVariables}> $sites
	 * @return TypedVariables
	 */
	private function merge(array $sites): array
	{
		if ($sites === []) {
			return [];
		}

		$merged = [];
		foreach ($sites as [, , $variables]) {
			foreach ($variables as $name => [$type, $certain]) {
				$merged[$name] = isset($merged[$name])
					? [TypeCombinator::union($merged[$name][0], $type), $merged[$name][1] && $certain]
					: [$type, $certain];
			}
		}

		foreach ($sites as [, , $variables]) {
			foreach (array_keys($merged) as $name) {
				if (!isset($variables[$name])) {
					$merged[$name][1] = false;
				}
			}
		}

		return $merged;
	}

	/**
	 * @param TypedVariables $entry
	 * @param non-empty-list<TypedVariables> $ends
	 * @param array<string, true> $written
	 * @param array<string, true> $unset
	 * @return Exit
	 */
	private function exit(array $entry, array $ends, array $written, array $unset): array
	{
		$atEnd = $this->merge($this->asSites($ends));
		$names = $written;
		foreach ($atEnd as $name => [$type, $certain]) {
			if (
				!isset($entry[$name])
				|| $entry[$name][1] !== $certain
				|| $this->descriptions->describe($entry[$name][0]) !== $this->descriptions->describe($type)
			) {
				$names[$name] = true;
			}
		}

		foreach (array_keys($entry) as $name) {
			if (!isset($atEnd[$name])) {
				$names[$name] = true;
			}
		}

		$exit = [];
		foreach (array_keys($names) as $name) {
			if (!isset($atEnd[$name])) {
				$exit[$name] = null;

				continue;
			}

			[$type, $certain] = $atEnd[$name];
			$exit[$name] = [
				$this->descriptions->describe($type),
				$certain,
				!$certain && (isset($unset[$name]) || ($entry[$name][1] ?? false)),
			];
		}

		return $exit;
	}

	/**
	 * @param non-empty-list<TypedVariables> $ends
	 * @return list<array{string, int, TypedVariables}>
	 */
	private function asSites(array $ends): array
	{
		$sites = [];
		foreach ($ends as $variables) {
			$sites[] = ['', 0, $variables];
		}

		return $sites;
	}

	/**
	 * @param array<Node> $nodes
	 * @return array{array<string, true>, array<string, true>}
	 */
	private function writtenNames(array $nodes): array
	{
		$visitor = new WrittenVariablesVisitor();
		$traverser = new NodeTraverser();
		$traverser->addVisitor($visitor);
		$traverser->traverse($nodes);

		return [$visitor->names, $visitor->unset];
	}

	/**
	 * @param TypedVariables $variables
	 * @return Variables
	 */
	private function describeVariables(array $variables): array
	{
		$described = [];
		foreach ($variables as $name => [$type, $certain]) {
			$described[$name] = [$this->descriptions->describe($type), $certain];
		}

		return $described;
	}

	/**
	 * @param list<array{string, int, TypedVariables}> $sites
	 * @return list<Site>
	 */
	private function describeSites(array $sites): array
	{
		$described = [];
		foreach ($sites as [$file, $line, $variables]) {
			$described[] = [$file, $line, $this->describeVariables($variables)];
		}

		return $described;
	}

}
