<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Summary;

use OriPhpstan\Spaghetti\Includes\ConstantTable;
use OriPhpstan\Spaghetti\Includes\ConstantTableBuilder;
use OriPhpstan\Spaghetti\Includes\IncludeGraph;
use OriPhpstan\Spaghetti\Includes\IncludeGraphBuilder;
use OriPhpstan\Spaghetti\Includes\IncludePathResolver;
use OriPhpstan\Spaghetti\Includes\SourceFacts;
use OriPhpstan\Spaghetti\Includes\SourceFiles;
use OriPhpstan\Spaghetti\Typing\OnceFlags;
use OriPhpstan\Spaghetti\Typing\Seed;
use OriPhpstan\Spaghetti\Typing\SeedStatement;
use OriPhpstan\Spaghetti\Typing\SeedVisitor;
use PhpParser\Node;
use PhpParser\Node\Expr\Include_;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Return_;
use PhpParser\NodeTraverser;
use PHPStan\Analyser\NodeScopeResolver;
use PHPStan\Analyser\Scope;
use PHPStan\Analyser\ScopeContext;
use PHPStan\Analyser\ScopeFactory;
use PHPStan\Type\Constant\ConstantIntegerType;
use PHPStan\Type\FileTypeMapper;
use PHPStan\Type\NullType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use function array_diff;
use function array_filter;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_merge;
use function array_reverse;
use function array_sum;
use function array_unique;
use function array_values;
use function count;
use function in_array;
use function is_string;
use function ksort;
use function max;
use function serialize;
use function sha1;
use function sha1_file;
use function sort;

/**
 * @phpstan-type TypedVariables array<string, array{Type, bool}>
 * @phpstan-type Statistics array{
 *     sweeps: int,
 *     walks: int,
 *     maxWalksOfAFile: int,
 *     cacheHits: int,
 *     parses: int,
 *     factMisses: int,
 *     graphRounds: int,
 *     forks: int,
 *     workerPeak: int,
 * }
 * @phpstan-import-type Variables from FileSummary
 * @phpstan-import-type Exit from FileSummary
 * @phpstan-import-type Site from FileSummary
 * @phpstan-import-type Header from FileSummary
 * @phpstan-import-type Walk from WalkCache
 */
final class SummaryBuilder
{

	private const MaxSweeps = 16;

	private const MaxGraphRounds = 4;

	private IncludeGraphBuilder $graphBuilder;

	private IncludePathResolver $pathResolver;

	private SourceFiles $sources;

	private SourceFacts $facts;

	private NodeScopeResolver $nodeScopeResolver;

	private ScopeFactory $scopeFactory;

	private TypeDescriptions $descriptions;

	/** @var list<string> */
	private array $onceTargets = [];

	private ConstantTableBuilder $constantTableBuilder;

	private ConstantTable $constants;

	private WalkRunner $runner;

	private FileTypeMapper $fileTypeMapper;

	/** @var Statistics */
	private array $statistics = [
		'sweeps' => 0,
		'walks' => 0,
		'maxWalksOfAFile' => 0,
		'cacheHits' => 0,
		'parses' => 0,
		'factMisses' => 0,
		'graphRounds' => 0,
		'forks' => 0,
		'workerPeak' => 0,
	];

	public function __construct(
		IncludeGraphBuilder $graphBuilder,
		IncludePathResolver $pathResolver,
		SourceFiles $sources,
		SourceFacts $facts,
		NodeScopeResolver $nodeScopeResolver,
		ScopeFactory $scopeFactory,
		TypeDescriptions $descriptions,
		ConstantTableBuilder $constantTableBuilder,
		ConstantTable $constants,
		WalkRunner $runner,
		FileTypeMapper $fileTypeMapper
	)
	{
		$this->fileTypeMapper = $fileTypeMapper;
		$this->runner = $runner;
		$this->constantTableBuilder = $constantTableBuilder;
		$this->constants = $constants;
		$this->graphBuilder = $graphBuilder;
		$this->pathResolver = $pathResolver;
		$this->sources = $sources;
		$this->facts = $facts;
		$this->nodeScopeResolver = $nodeScopeResolver;
		$this->scopeFactory = $scopeFactory;
		$this->descriptions = $descriptions;
	}

	/**
	 * @return Statistics
	 */
	public function getStatistics(): array
	{
		return $this->statistics;
	}

	/**
	 * @param list<string> $files
	 * @param array<string, FileSummary> $seed
	 */
	public function build(array $files, SummaryStore $store, WalkCache $cache, string $salt, array $seed): void
	{
		$this->constantTableBuilder->build($files, $this->pathResolver, $this->constants);
		// Paths only the scope resolves (a variable holding a few strings) give edges the walks find; the graph is built
		// again with them, so that they order the files and give their targets entries as the static ones do.
		$scopeTargets = [];
		$forks = $this->runner->getForks();
		$walks = [];
		$hits = 0;
		$sweeps = 0;
		$rounds = 0;
		/** @var array<string, array<string, list<Site>>> $records */
		$records = [];
		$seeded = [];
		do {
			$rounds++;
			$graph = $this->graphBuilder->build($files, $scopeTargets);
			$store->putGraph($graph->getNoOpSites(), $graph->getCycleSites(), $graph->getOnceTargets());
			$this->onceTargets = $graph->getOnceTargets();
			$order = [];
			foreach ($graph->getOrder() as $file) {
				if ($graph->isIncludeOnly($file) || $graph->getSitesIn($file) !== []) {
					$order[] = $file;
				}
			}

			[$mentioned, $reads] = $this->readSets($graph, $order);
			[$demands, $needs] = $this->demandSets($graph, $order, $mentioned, $reads);
			$noOpSites = $graph->getNoOpSites();
			$graphDigest = sha1(serialize([
				$salt,
				$noOpSites,
				$this->onceTargets,
				$graph->getCycleSites(),
				$this->constants->all(),
			]));

			// The previous build's summaries and include sites, so that what did not change is found in the cache.
			foreach ($order as $file) {
				if (!isset($seed[$file]) || isset($seeded[$file])) {
					continue;
				}

				$seeded[$file] = true;
				$store->put($file, $seed[$file]);
				foreach ($seed[$file]->sites as $site) {
					$records[$file][$site[0]][] = $site;
				}
			}

			$inputs = [];
			$consumed = [];
			$unsettled = [];
			/** @var array<string, array<int, array<string, true>>> $found */
			$found = [];
			$unresolved = [];
			foreach ($order as $file) {
				foreach ($graph->getSitesIn($file) as $site) {
					if ($site->targets === null || isset($scopeTargets[$file][$site->line])) {
						$unresolved[$file][$site->line] = true;
					}
				}
			}

			$levels = $this->levels($graph, $order, $noOpSites);
			for ($sweep = 1; ; $sweep++) {
				$changed = false;
				// Included files first, so that an includer sees their exits; their entries come from the previous sweep. The
				// files of one level neither include each other nor read each other's summaries, so they are walked at once.
				foreach ($levels as $level) {
					$prepared = [];
					foreach ($level as $file) {
						$fileSites = [];
						foreach ($order as $includer) {
							foreach ($records[$file][$includer] ?? [] as $site) {
								$fileSites[] = $site;
							}
						}

						$entry = $graph->isIncludeOnly($file) ? $this->merge($this->resolveSites($fileSites)) : [];
						$describedEntry = $this->describeVariables($entry);
						$digest = $this->inputsDigest(
							$describedEntry,
							$consumed[$file] ?? [],
							$needs[$file] ?? [],
							$store,
						);
						if (($inputs[$file] ?? null) === $digest) {
							continue;
						}

						if ($sweep > self::MaxSweeps) {
							$unsettled[] = $file;

							continue;
						}

						$changed = true;
						$key = sha1(serialize([
							$graphDigest,
							$file,
							sha1_file($file),
							$reads[$file],
							$demands[$file],
							$describedEntry,
						]));
						$walk = null;
						$walkConsumed = [];
						foreach ($cache->get($file, $key) as $cached) {
							if (
								$cached['consumed'] === $this->consumedDigests(
									array_keys($cached['consumed']),
									$needs[$file] ?? [],
									$store,
								)
							) {
								$walk = $cached['walk'];
								$walkConsumed = $cached['consumed'];
								$hits++;

								break;
							}
						}

						$prepared[$file] = [$entry, $describedEntry, $fileSites, $key, $walk, $walkConsumed];
					}

					$walked = $this->runner->run(
						array_keys(array_filter($prepared, static fn (array $file): bool => $file[4] === null)),
						fn (string $file): array => $this->walk(
							$file,
							$prepared[$file][0],
							$prepared[$file][1],
							$prepared[$file][2],
							$this->sources->parse($file),
							$this->facts->of($file)['script'],
							$reads,
							$demands[$file],
							$noOpSites,
							$store,
						),
					);
					$consumedDigests = [];
					foreach ($walked as $file => $walk) {
						$walks[$file] = ($walks[$file] ?? 0) + 1;
						$consumedDigests[$file] = $this->consumedDigests(
							$walk['consumed'],
							$needs[$file] ?? [],
							$store,
						);
					}

					foreach ($prepared as $file => [, $describedEntry, $fileSites, $key, $walk, $walkConsumed]) {
						if ($walk === null) {
							$walk = $walked[$file];
							$walkConsumed = $consumedDigests[$file];
						}

						$cache->put($file, $key, $walkConsumed, $walk);

						$store->put(
							$file,
							new FileSummary(
								$describedEntry,
								$walk['exit'],
								$walk['includeType'],
								$fileSites,
								$walk['header'],
							),
						);
						$consumed[$file] = $walk['consumed'];
						$inputs[$file] = $this->inputsDigest(
							$describedEntry,
							$consumed[$file],
							$needs[$file] ?? [],
							$store,
						);
						foreach ($records as $target => $byIncluder) {
							if (isset($byIncluder[$file]) && !isset($walk['sites'][$target])) {
								unset($records[$target][$file]);
							}
						}

						foreach ($walk['sites'] as $target => $sites) {
							$records[$target][$file] = $sites;
						}

						foreach ($walk['resolved'] as $line => $targets) {
							if (!isset($unresolved[$file][$line])) {
								continue;
							}

							foreach ($targets as $target) {
								$found[$file][$line][$target] = true;
							}
						}
					}
				}

				if (!$changed || $sweep > self::MaxSweeps) {
					$sweeps += $sweep;

					break;
				}
			}

			$next = $scopeTargets;
			foreach ($found as $file => $lines) {
				foreach ($lines as $line => $targets) {
					$next[$file][$line] = array_values(array_unique(array_merge(
						$next[$file][$line] ?? [],
						array_keys($targets),
					)));
					sort($next[$file][$line]);
				}
			}

			ksort($next);
			$grown = $next !== $scopeTargets;
			$scopeTargets = $next;
		} while ($grown && $rounds < self::MaxGraphRounds);

		foreach (array_keys($store->all()) as $file) {
			if (!in_array($file, $order, true)) {
				$store->remove($file);
			}
		}

		$this->statistics = [
			'sweeps' => $sweeps,
			'walks' => array_sum($walks),
			'maxWalksOfAFile' => $walks === [] ? 0 : max($walks),
			'cacheHits' => $hits,
			'parses' => $this->sources->getParseCount(),
			'factMisses' => $this->facts->getMissCount(),
			'graphRounds' => $rounds,
			'forks' => $this->runner->getForks() - $forks,
			'workerPeak' => $this->runner->getWorkerPeak(),
		];
		$this->sources->release();
		sort($unsettled);
		$store->putUnsettled($unsettled);
	}

	/**
	 * The files by their height in the include graph: a level includes only files of lower levels.
	 *
	 * @param list<string> $order
	 * @param array<string, true> $noOpSites
	 * @return list<list<string>>
	 */
	private function levels(IncludeGraph $graph, array $order, array $noOpSites): array
	{
		$heights = [];
		$levels = [];
		foreach (array_reverse($order) as $file) {
			$height = 0;
			foreach ($graph->getSitesIn($file) as $site) {
				foreach ($site->targets ?? [] as $target) {
					if (
						isset($heights[$target])
						&& !isset($noOpSites[IncludeGraph::siteKey($file, $site->line, $target)])
					) {
						$height = max($height, $heights[$target] + 1);
					}
				}
			}

			$heights[$file] = $height;
			$levels[$height][] = $file;
		}

		ksort($levels);

		return array_values($levels);
	}

	/**
	 * @param list<string> $files
	 * @param array<string, array<string, true>|null> $needs
	 * @return array<string, string|null>
	 */
	private function consumedDigests(array $files, array $needs, SummaryStore $store): array
	{
		$digests = [];
		foreach ($files as $file) {
			$summary = $store->get($file);
			$digests[$file] = $summary === null
				? null
				: sha1(serialize([
					$summary->exit === null ? null : self::demanded(
						$summary->exit,
						array_key_exists($file, $needs) ? $needs[$file] : null,
					),
					$summary->includeType,
				]));
		}

		return $digests;
	}

	/**
	 * @param list<Site> $sites
	 * @return list<array{string, int, TypedVariables}>
	 */
	private function resolveSites(array $sites): array
	{
		$resolved = [];
		foreach ($sites as [$file, $line, $variables]) {
			$typed = [];
			foreach ($variables as $name => [$description, $certain]) {
				$typed[$name] = [$this->descriptions->resolve($description), $certain];
			}

			$resolved[] = [$file, $line, $typed];
		}

		return $resolved;
	}

	/**
	 * @param Variables $entry
	 * @param list<string> $consumed
	 * @param array<string, array<string, true>|null> $needs
	 */
	private function inputsDigest(array $entry, array $consumed, array $needs, SummaryStore $store): string
	{
		return sha1(serialize([$entry, $this->consumedDigests($consumed, $needs, $store)]));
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
	 * @param array<string, array<string, true>|null> $mentioned
	 * @param array<string, array<string, true>|null> $reads
	 * @return array{array<string, array<string, true>|null>, array<string, array<string, array<string, true>|null>>}
	 */
	private function demandSets(IncludeGraph $graph, array $order, array $mentioned, array $reads): array
	{
		// After including a file, what the includer needs: what it mentions, what the other files it includes may read,
		// and what its own includers need from it. A file's exit keeps what any of its includers needs.
		$demands = [];
		$needs = [];
		foreach ($order as $file) {
			$demands[$file] = [];
		}

		do {
			$changed = false;
			foreach ($order as $includer) {
				$targets = [];
				$all = $mentioned[$includer] === null || ($graph->isIncludeOnly(
					$includer,
				) && $demands[$includer] === null);
				foreach ($graph->getSitesIn($includer) as $site) {
					if ($site->targets === null && !$site->inFunction) {
						$all = true;
					}

					foreach ($site->targets ?? [] as $target) {
						$targets[$target][] = $site;
					}
				}

				foreach ($targets as $target => $sites) {
					$need = $all ? null : ($mentioned[$includer] ?? []) + ($graph->isIncludeOnly(
						$includer,
					) ? $demands[$includer] ?? [] : []);
					foreach ($targets as $other => $otherSites) {
						if ($need === null) {
							break;
						}

						if ($other === $target && count($sites) < 2 && !$sites[0]->inLoop) {
							continue;
						}

						$otherReads = array_key_exists($other, $reads) ? $reads[$other] : [];
						$need = $otherReads === null ? null : $need + $otherReads;
					}

					foreach ($sites as $site) {
						if ($site->inFunction) {
							$need = null;
						}
					}

					$needs[$includer][$target] = $need;
				}
			}

			foreach ($order as $file) {
				$demand = [];
				foreach ($graph->getSitesOf($file) as $site) {
					if (!array_key_exists($site->file, $needs) || !array_key_exists($file, $needs[$site->file])) {
						continue;
					}

					$need = $needs[$site->file][$file];
					if ($need === null || $demand === null) {
						$demand = null;

						continue;
					}

					$demand += $need;
				}

				if ($demand !== $demands[$file]) {
					$demands[$file] = $demand;
					$changed = true;
				}
			}
		} while ($changed);

		return [$demands, $needs];
	}

	/**
	 * @param TypedVariables $entry
	 * @param Variables $describedEntry
	 * @param list<Site> $fileSites
	 * @param array<Node> $nodes
	 * @param array<string, array<string, true>|null> $reads
	 * @param array<string, true>|null $demand
	 * @param array<string, true> $noOpSites
	 * @return Walk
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
		$stored = $store->get($file);
		$previous = $stored ?? FileSummary::empty();
		$store->put($file, new FileSummary(
			$describedEntry,
			$previous->exit,
			$previous->includeType,
			$fileSites,
			$previous->header,
		));
		$store->startReading();

		$sites = [];
		$resolved = [];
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
				&$resolved,
				&$ends,
				&$returns,
				&$reachesEnd,
				&$entered,
				&$base
			): void {
				if ($node instanceof Include_) {
					$targets = $this->pathResolver->resolve($node->expr, $file, $scope);
					if ($targets !== null) {
						if ($this->pathResolver->resolve($node->expr, $file) === null) {
							foreach ($targets as $target) {
								$resolved[$node->getStartLine()][$target] = true;
							}
						}

						$variables = $this->variables($scope);
						foreach ($targets as $target) {
							if (!isset($noOpSites[IncludeGraph::siteKey($file, $node->getStartLine(), $target)])) {
								$sites[$target][] = [$file, $node->getStartLine(), $this->describeVariables(
									self::readable(
										$variables,
										array_key_exists($target, $reads) ? $reads[$target] : [],
									),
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

		$consumed = array_values(array_diff($store->stopReading(), [$file]));
		if ($stored === null) {
			$store->remove($file);
		} else {
			$store->put($file, $stored);
		}

		return [
			'exit' => !$script
				? []
				: ($ends === [] ? null : self::demanded(
					$this->exit($base ?? $entry, $ends, $written, $unset),
					$demand,
				)),
			'includeType' => $returns === [] ? 'never' : $this->descriptions->describe(
				TypeCombinator::union(...$returns),
			),
			'sites' => $sites,
			'header' => $this->header($file, $nodes),
			'consumed' => $consumed,
			'resolved' => array_map(static fn (array $targets): array => array_keys($targets), $resolved),
		];
	}

	/**
	 * @param array<Node> $nodes
	 * @return Header
	 */
	private function header(string $file, array $nodes): array
	{
		$header = SeedVisitor::header($nodes);
		if ($header === null) {
			return [];
		}

		[$doc, $line, $assigned] = $header;
		$declared = [];
		foreach ($this->fileTypeMapper->getResolvedPhpDoc(
			$file,
			null,
			null,
			null,
			$doc,
		)->getVarTags() as $name => $varTag) {
			if (is_string($name) && !isset($assigned[$name])) {
				$declared[$name] = [$this->descriptions->describe($varTag->getType()), $line];
			}
		}

		return $declared;
	}

	/**
	 * @param list<string> $order
	 * @return array{array<string, array<string, true>|null>, array<string, array<string, true>|null>}
	 */
	private function readSets(IncludeGraph $graph, array $order): array
	{
		$reads = [];
		foreach ($order as $file) {
			$reads[$file] = $this->facts->of($file)['reads'];
		}

		$mentioned = $reads;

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

		return [$mentioned, $reads];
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
		return $node instanceof SeedStatement && $node->seed === $method;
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

}
