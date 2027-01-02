<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Summary;

use OriPhpstan\Spaghetti\Includes\ConstantTable;
use OriPhpstan\Spaghetti\Includes\ConstantTableBuilder;
use OriPhpstan\Spaghetti\Includes\ExcludedCode;
use OriPhpstan\Spaghetti\Includes\IncludeDemands;
use OriPhpstan\Spaghetti\Includes\IncludeGraph;
use OriPhpstan\Spaghetti\Includes\IncludeGraphBuilder;
use OriPhpstan\Spaghetti\Includes\IncludePathResolver;
use OriPhpstan\Spaghetti\Includes\IncludeReach;
use OriPhpstan\Spaghetti\Includes\OutsideFiles;
use OriPhpstan\Spaghetti\Includes\PathExpressions;
use OriPhpstan\Spaghetti\Includes\SiteFile;
use OriPhpstan\Spaghetti\Includes\SourceFacts;
use OriPhpstan\Spaghetti\Includes\SourceFiles;
use OriPhpstan\Spaghetti\Includes\TopLevelTries;
use OriPhpstan\Spaghetti\Seam\BuildJob;
use OriPhpstan\Spaghetti\Seam\BuildWorkers;
use OriPhpstan\Spaghetti\Seam\Effects\FileFlow;
use OriPhpstan\Spaghetti\Seam\Effects\OutputFlows;
use OriPhpstan\Spaghetti\Seam\Effects\ReadVariables;
use OriPhpstan\Spaghetti\Seam\FilePaths;
use OriPhpstan\Spaghetti\Seam\LockedWalks;
use OriPhpstan\Spaghetti\Seam\Packages;
use OriPhpstan\Spaghetti\Seam\WalkDependencies;
use OriPhpstan\Spaghetti\Typing\IncludeContexts;
use OriPhpstan\Spaghetti\Typing\IncludeEnds;
use OriPhpstan\Spaghetti\Typing\IncludeRuns;
use OriPhpstan\Spaghetti\Typing\OnceFlags;
use OriPhpstan\Spaghetti\Typing\ReadNames;
use OriPhpstan\Spaghetti\Typing\Seed;
use OriPhpstan\Spaghetti\Typing\SeedStatement;
use OriPhpstan\Spaghetti\Typing\SeedVisitor;
use OriPhpstan\Spaghetti\Typing\WrittenNames;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Include_;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Return_;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\NodeScopeResolver;
use PHPStan\Analyser\Scope;
use PHPStan\Analyser\ScopeContext;
use PHPStan\Analyser\ScopeFactory;
use PHPStan\Dependency\Dependencies;
use PHPStan\Node\InvalidateExprNode;
use PHPStan\Node\VariableAssignNode;
use PHPStan\Type\Constant\ConstantIntegerType;
use PHPStan\Type\NeverType;
use PHPStan\Type\NullType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use function array_diff_key;
use function array_fill_keys;
use function array_filter;
use function array_flip;
use function array_intersect;
use function array_intersect_key;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_merge;
use function array_pop;
use function array_push;
use function array_replace;
use function array_reverse;
use function array_shift;
use function array_sum;
use function array_unique;
use function array_values;
use function assert;
use function count;
use function fnmatch;
use function in_array;
use function is_array;
use function is_file;
use function is_string;
use function ksort;
use function max;
use function realpath;
use function serialize;
use function sha1;
use function sort;
use const FNM_PATHNAME;

/**
 * Walks each file once per context: the variables an include site passes it, restricted to what the file may read. A
 * page is walked once; at each include its walk gets the included file's exit for the context, walking it if needed.
 *
 * @phpstan-type TypedVariables array<string, array{Type, bool}>
 * @phpstan-type Statistics array{
 *     walks: int,
 *     maxWalksOfAFile: int,
 *     contexts: int,
 *     cacheHits: int,
 *     parses: int,
 *     factMisses: int,
 *     graphRounds: int,
 *     forks: int,
 *     spawns: int,
 * }
 * @phpstan-type WalkedScript array{entry: Variables, included: bool, result: Result, header: Declared, outputs: Declared, invalidOutputs: list<array{string, string, int}>, resolved: array<int, list<string>>, digest: string, typedWrites: list<string>, typedCertain: list<string>, defines: list<string>, lineTypes: array<string, array<int, string>>, names: array<string, list<string>|null>, optional: list<string>}
 * @phpstan-type Context array{entry: Variables, included: bool, result: Result, header: Declared, outputs: Declared, invalidOutputs: list<array{string, string, int}>, resolved: array<int, list<string>>, digest: string, dependencies: Recorded, typedWrites: list<string>, typedCertain: list<string>, defines: list<string>, lineTypes: array<string, array<int, string>>, names: array<string, list<string>|null>, optional: list<string>}
 * @phpstan-type Reads list<array{string, bool, string, Origins|null, bool}>
 * @phpstan-type Consumed list<array{string, Variables, string, string}>
 * @phpstan-type Reached list<array{string, string}>
 * @phpstan-type Job array{contexts: list<array{string, string, Context, Reached}>, walks: array<string, int>, hits: int}
 * @phpstan-type State array{files: list<string>, scopeTargets: array<string, array<int, list<string>>>, salt: string, memo: array<string, array<string, Context>>, reaches: array<string, array<string, Reached>>, entries: array<string, Variables>|null}
 * @phpstan-import-type Variables from FileSummary
 * @phpstan-import-type Exit from FileSummary
 * @phpstan-import-type Declared from FileSummary
 * @phpstan-import-type Result from FileSummary
 * @phpstan-import-type Requires from FileSummary
 * @phpstan-import-type OpaqueRead from FileSummary
 * @phpstan-import-type Origins from ReadVariables
 * @phpstan-import-type Recorded from WalkDependencies
 * @phpstan-import-type Facts from SourceFacts
 * @phpstan-import-type Foreign from SummaryStore
 * @phpstan-import-type Overwrite from SummaryStore
 * @phpstan-import-type Clobber from SummaryStore
 * @phpstan-import-type Signature from HeaderTypes
 * @phpstan-import-type NotFollowed from OutsideFiles
 */
final class SummaryBuilder
{

	private const MaxGraphRounds = 4;

	private IncludeGraphBuilder $graphBuilder;

	private IncludePathResolver $pathResolver;

	private SourceFiles $sources;

	private SourceFacts $facts;

	private NodeScopeResolver $nodeScopeResolver;

	private ScopeFactory $scopeFactory;

	private TypeDescriptions $descriptions;

	private EntryUnions $unions;

	private ConstantTableBuilder $constantTableBuilder;

	private ConstantTable $constants;

	private BuildWorkers $workers;

	private HeaderTypes $headerTypes;

	private FileUniverse $universe;

	private ExcludedCode $excludedCode;

	private OutsideFiles $outsideFiles;

	/** @var array<string, true> */
	private array $analysed = [];

	/** @var array<string, string> the content hashes of the files outside the analysed paths the round's graph includes */
	private array $foreignHashes = [];

	private WalkDependencies $dependencies;

	private LockedWalks $lockedWalks;

	private SummarySalt $summarySalt;

	/** @var list<string> */
	private array $onceTargets = [];

	private ?WalkCache $cache = null;

	private ?SummaryStore $store = null;

	private string $graphDigest = '';

	/** @var array<string, true> */
	private array $summarized = [];

	/** @var array<string, array<string, true>|null> */
	private array $demands = [];

	/** @var array<string, array<int, true>> per page of which only the includes matter, those that get something of it */
	private array $pageSites = [];

	/** @var array<string, array<string, true>> per file the names whose writes are typed per line */
	private array $lineNames = [];

	/** @var array<string, array<string, true>|null> */
	private array $writes = [];

	/** @var array<string, array<string, true>|null> */
	private array $ownWrites = [];

	/** @var array<string, string> */
	private array $keyParts = [];

	/** @var array<string, array<string, Context>> */
	private array $memo = [];

	/** @var array<string, array<string, Reached>> */
	private array $reaches = [];

	/** @var array<string, array{string, string, Context, Reached}> */
	private array $touched = [];

	/** @var array<string, true> the contexts the jobs of this process returned for the step the build is in */
	private array $returned = [];

	/** @var list<array<string, array{string, Variables, string, string}>> */
	private array $consuming = [];

	/** @var array<string, true> */
	private array $walking = [];

	/** @var array<string, int> */
	private array $walks = [];

	private int $hits = 0;

	private bool $lookUpOnly = false;

	/** @var list<string> */
	private array $files = [];

	/** @var array<string, array<int, list<string>>> */
	private array $scopeTargets = [];

	private string $salt = '';

	/** @var array<string, Variables>|null the entries of the jobs of the included files, null: of the pages */
	private ?array $jobEntries = null;

	/** @var Statistics */
	private array $statistics = [
		'walks' => 0,
		'maxWalksOfAFile' => 0,
		'contexts' => 0,
		'cacheHits' => 0,
		'parses' => 0,
		'factMisses' => 0,
		'graphRounds' => 0,
		'forks' => 0,
		'spawns' => 0,
	];

	/** @var array<string, array<string, true>|null> */
	private array $reads = [];

	private OutputFlows $flows;

	/** @var array<string, array<string, mixed>> by include-only file, the inputs its header declares */
	private array $inputs = [];

	private IncludeRuns $runs;

	private IncludeContexts $contexts;

	private IncludeEnds $includeEnds;

	private WrittenNames $writtenNames;

	/** @var list<string> */
	private array $entryScripts;

	private bool $checkMaybeUndefinedVariables;

	private bool $cliArgumentsVariablesRegistered;

	private SiteFile $siteFile;

	private Packages $packages;

	/**
	 * @param list<string>|null $entryScripts
	 */
	public function __construct(
		IncludeGraphBuilder $graphBuilder,
		IncludePathResolver $pathResolver,
		SourceFiles $sources,
		SourceFacts $facts,
		NodeScopeResolver $nodeScopeResolver,
		ScopeFactory $scopeFactory,
		TypeDescriptions $descriptions,
		EntryUnions $unions,
		ConstantTableBuilder $constantTableBuilder,
		ConstantTable $constants,
		BuildWorkers $workers,
		HeaderTypes $headerTypes,
		FileUniverse $universe,
		ExcludedCode $excludedCode,
		OutsideFiles $outsideFiles,
		WalkDependencies $dependencies,
		LockedWalks $lockedWalks,
		SummarySalt $summarySalt,
		OutputFlows $flows,
		IncludeRuns $runs,
		IncludeContexts $contexts,
		IncludeEnds $includeEnds,
		WrittenNames $writtenNames,
		string $currentWorkingDirectory,
		?array $entryScripts,
		bool $checkMaybeUndefinedVariables,
		bool $cliArgumentsVariablesRegistered,
		SiteFile $siteFile,
		Packages $packages
	)
	{
		$this->packages = $packages;
		$this->siteFile = $siteFile;
		$this->cliArgumentsVariablesRegistered = $cliArgumentsVariablesRegistered;
		$this->checkMaybeUndefinedVariables = $checkMaybeUndefinedVariables;
		$this->entryScripts = [];
		foreach ($entryScripts ?? [] as $pattern) {
			$path = FilePaths::absolute($currentWorkingDirectory, $pattern);
			$real = realpath($path);
			$this->entryScripts[] = FilePaths::normalized($real !== false ? $real : $path);
		}

		$this->runs = $runs;
		$this->contexts = $contexts;
		$this->includeEnds = $includeEnds;
		$this->writtenNames = $writtenNames;
		$this->flows = $flows;
		$this->dependencies = $dependencies;
		$this->lockedWalks = $lockedWalks;
		$this->summarySalt = $summarySalt;
		$this->graphBuilder = $graphBuilder;
		$this->pathResolver = $pathResolver;
		$this->sources = $sources;
		$this->facts = $facts;
		$this->nodeScopeResolver = $nodeScopeResolver;
		$this->scopeFactory = $scopeFactory;
		$this->descriptions = $descriptions;
		$this->unions = $unions;
		$this->constantTableBuilder = $constantTableBuilder;
		$this->constants = $constants;
		$this->workers = $workers;
		$this->headerTypes = $headerTypes;
		$this->outsideFiles = $outsideFiles;
		$this->excludedCode = $excludedCode;
		$this->universe = $universe;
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
	 */
	public function build(array $files, SummaryStore $store, WalkCache $cache, string $salt): void
	{
		$this->store = $store;
		$this->cache = $cache;
		$this->walks = [];
		$this->hits = 0;
		$this->files = $files;
		$this->analysed = array_fill_keys($files, true);
		$this->salt = $salt;
		$this->dependencies->reset($files);
		$this->unions->start($cache->getUnions());
		// Paths only the scope resolves (a variable holding a few strings) give edges the walks find; the graph is built
		// again with them, so that they order the files and give their targets entries as the static ones do.
		$scopeTargets = [];
		$forks = $this->workers->getForks();
		$spawns = $this->workers->getSpawns();
		$rounds = 0;
		try {
			do {
				$rounds++;
				[$graph, $order] = $this->startRound($scopeTargets);
				$real = $this->walkPages($graph, $order);
				$entries = $this->unionEntries($graph, $order, $real);
				$this->walkUnions($order, $entries);
				$this->assemble($graph, $order, $entries, $real);

				$next = $this->foundTargets($graph, $order, $scopeTargets);
				$grown = $next !== $scopeTargets;
				$scopeTargets = $next;
			} while ($grown && $rounds < self::MaxGraphRounds);
		} finally {
			$store->useResolver(null, []);
		}

		$cache->putUnions($this->unions->getKept());

		foreach (array_keys($store->all()) as $file) {
			if (!isset($this->summarized[$file])) {
				$store->remove($file);
			}
		}

		$contexts = 0;
		$dependencies = [];
		foreach ($this->memo as $byContext) {
			$contexts += count($byContext);
			foreach ($byContext as $walked) {
				$dependencies[] = $walked['dependencies'];
			}
		}

		// What a file outside the analysed paths declares and reads, and whether it has code, decides what its includers get.
		$dependencies[] = WalkDependencies::ofFiles($this->foreignHashes);
		$store->putDependencies(WalkDependencies::union($dependencies));

		$this->statistics = [
			'walks' => array_sum($this->walks),
			'maxWalksOfAFile' => $this->walks === [] ? 0 : max($this->walks),
			'contexts' => $contexts,
			'cacheHits' => $this->hits,
			'parses' => $this->sources->getParseCount(),
			'factMisses' => $this->facts->getMissCount(),
			'graphRounds' => $rounds,
			'forks' => $this->workers->getForks() - $forks,
			'spawns' => $this->workers->getSpawns() - $spawns,
		];
		$this->memo = [];
		$this->reaches = [];
		$this->touched = [];
		$this->returned = [];
		$this->sources->release();
	}

	/**
	 * In a spawned worker: the build as the main process had it when it wrote the state (state()).
	 *
	 * @param array<mixed> $state
	 */
	public function resume(array $state, SummaryStore $store, string $walkDirectory): void
	{
		$salt = $state['salt'] ?? null;
		assert(is_string($salt));
		/** @var list<string> $files */
		$files = $state['files'];
		/** @var array<string, array<int, list<string>>> $scopeTargets */
		$scopeTargets = $state['scopeTargets'];
		/** @var array<string, array<string, Context>> $memo */
		$memo = $state['memo'];
		/** @var array<string, array<string, Reached>> $reaches */
		$reaches = $state['reaches'];
		/** @var array<string, Variables>|null $entries */
		$entries = $state['entries'];
		$this->store = $store;
		$this->cache = new WalkCache($walkDirectory, $salt);
		$this->walks = [];
		$this->hits = 0;
		$this->files = $files;
		$this->analysed = array_fill_keys($files, true);
		$this->salt = $salt;
		$this->dependencies->reset($files);
		$this->startRound($scopeTargets);
		$this->memo = $memo;
		$this->reaches = $reaches;
		$this->returned = [];
		$this->jobEntries = $entries;
	}

	/**
	 * The job of a page or, with the entries of the included files, of an included file.
	 *
	 * @return Job
	 */
	public function runJob(string $file): array
	{
		return $this->jobEntries === null
			? $this->job($file, [], false)
			: $this->job($file, $this->jobEntries[$file], true);
	}

	/**
	 * @param array<string, array<int, list<string>>> $scopeTargets
	 * @return array{IncludeGraph, list<string>}
	 */
	private function startRound(array $scopeTargets): array
	{
		$store = $this->store;
		assert($store instanceof SummaryStore);
		$this->scopeTargets = $scopeTargets;
		$graph = $this->graph($scopeTargets);
		$order = $this->prepare($graph, $this->salt);
		$store->useResolver(
			fn (string $target, array $entry, string $context): ?array => $this->resolve($target, $entry, $context),
			$this->reads,
		);

		return [$graph, $order];
	}

	/**
	 * The graph with the constants its files define, those outside the analysed paths too, which may name more files.
	 *
	 * @param array<string, array<int, list<string>>> $scopeTargets
	 */
	private function graph(array $scopeTargets): IncludeGraph
	{
		$outside = [];
		do {
			$known = count($outside);
			$this->constantTableBuilder->build(
				$this->files,
				array_keys($outside),
				$this->pathResolver,
				$this->constants,
			);
			$graph = $this->graphBuilder->build($this->files, $scopeTargets);
			$outside += array_diff_key(array_fill_keys($graph->getFiles(), true), $this->analysed);
		} while (count($outside) !== $known);

		return $graph;
	}

	/**
	 * What a spawned worker needs to run the jobs as this process would.
	 *
	 * @return State
	 */
	private function state(): array
	{
		$this->facts->save();

		return [
			'files' => $this->files,
			'scopeTargets' => $this->scopeTargets,
			'salt' => $this->salt,
			'memo' => $this->memo,
			'reaches' => $this->reaches,
			'entries' => $this->jobEntries,
		];
	}

	/**
	 * @return list<string>
	 */
	private function prepare(IncludeGraph $graph, string $salt): array
	{
		$store = $this->store;
		assert($store instanceof SummaryStore);
		$this->onceTargets = $this->scopeFlags($graph);
		$store->putGraph(
			$graph->getNoOpSites(),
			$graph->getCycleSites(),
			$this->onceTargets,
			$graph->getUnfollowedSites(),
		);
		$foreign = $this->foreign($graph);
		$store->putForeign($foreign);
		$store->putInternal($this->internal($graph, $foreign));
		$foreignReach = [];
		foreach ($foreign as $file => $foreignFile) {
			if ($foreignFile['notFollowed'] !== null) {
				$foreignReach[$file] = [$foreignFile['header'], $foreignFile['outputs'] + $foreignFile['overwrites']];
			}
		}

		$scripts = [];
		foreach ($graph->getFiles() as $file) {
			if (!$this->isIncludeOnly($graph, $file)) {
				$scripts[$file] = true;
			}
		}

		$this->inputs = $this->declaredInputs($graph);
		$store->putSignatures($this->signatures($graph, $foreign));
		$store->putIncludeReach(
			IncludeReach::build($graph, $this->facts, $scripts, $foreignReach, $this->inputs),
		);
		$order = [];
		$this->summarized = [];
		foreach ($graph->getOrder() as $file) {
			if ($graph->isIncludeOnly($file) || $graph->getSitesIn($file) !== [] || $this->isShared($file)) {
				$order[] = $file;
				$this->summarized[$file] = true;
			}
		}

		$this->pageSites = $this->pageSites($graph, $order);
		$store->putFlags($graph->reachOf($this->onceTargets));
		[$mentioned, $reads] = $this->readSets($graph, $order);
		$this->reads = array_diff_key($reads, $foreignReach);
		$foreignWrites = $this->foreignWrites();
		$writes = $foreignWrites;
		foreach ($order as $file) {
			$facts = $this->facts->of($file);
			$writes[$file] = $facts['writes'] === null ? null : $facts['writes'] + array_fill_keys(
				array_keys($facts['outputs']),
				true,
			);
		}

		$this->writes = self::closeOverIncludes($graph, $order, $writes);
		$store->putClobbered($this->clobbered($order));
		$own = $foreignWrites;
		foreach ($order as $file) {
			$facts = $this->facts->of($file);
			$own[$file] = $facts['writes'] === null
				? null
				: $facts['assigns'] + $facts['unsets'] + array_fill_keys(array_keys($facts['outputs']), true);
		}

		$this->ownWrites = self::closeOverIncludes($graph, $order, $own);
		$this->demands = IncludeDemands::of($graph, $order, $mentioned, $reads);
		$this->lineNames = $this->lineNames($graph, $order);
		$names = [];
		foreach ($order as $file) {
			foreach ($this->facts->of($file)['names'] as $name) {
				$names[$name] = true;
			}
		}

		$this->graphDigest = sha1(serialize([
			$salt,
			$this->summarySalt->internalSymbols(array_keys($names)),
			// A walk asks of the sites of its own file and of the traits its classes use, both compared whole.
			$graph->getSpecialSites(),
			$this->onceTargets,
			$this->constants->all(),
		]));
		$this->keyParts = [];
		foreach ($order as $file) {
			// How the file's walk derives the contexts of the files it includes.
			$targetReads = [];
			$foreignTargets = [];
			foreach ($graph->getSitesIn($file) as $site) {
				foreach ($site->targets ?? [] as $target) {
					$targetReads[$target] = [
						array_key_exists($target, $this->reads) ? $this->reads[$target] : [],
						$store->flagsOf($target),
						$store->signatureOf($target),
						$store->clobberedBy($target),
					];
					if (isset($foreign[$target]) && $foreign[$target]['notFollowed'] !== null) {
						$foreignTargets[$target] = $foreign[$target];
					}
				}
			}

			ksort($targetReads);
			ksort($foreignTargets);
			$this->keyParts[$file] = sha1(serialize([
				$this->sources->identityOf($file),
				$this->reads[$file],
				$store->flagsOf($file),
				$this->demands[$file],
				$this->writes[$file],
				self::sortedNames($this->lineNames[$file] ?? []),
				$targetReads,
				$foreignTargets,
				$this->pageSites[$file] ?? null,
			]));
		}

		$this->memo = [];
		$this->reaches = [];
		$this->touched = [];

		return $order;
	}

	/**
	 * The pages of which only what their includes get is needed: no file includes them and no header describes them.
	 *
	 * @param list<string> $order
	 * @return array<string, array<int, true>>
	 */
	private function pageSites(IncludeGraph $graph, array $order): array
	{
		$pages = [];
		foreach ($order as $file) {
			$facts = $this->facts->of($file);
			if (
				$graph->isIncludeOnly($file)
				|| $facts['header'] !== null
				|| $facts['outputs'] !== []
				|| $facts['optionals'] !== []
			) {
				continue;
			}

			$pages[$file] = [];
			foreach ($graph->getSitesIn($file) as $site) {
				if (
					$site->targets === null
					|| array_intersect_key(array_flip($site->targets), $this->summarized) !== []
				) {
					$pages[$file][$site->position] = true;
				}
			}
		}

		return $pages;
	}

	/**
	 * What the scopes of the walks and of PHPStan's analysis keep per path: the `_once` targets, whether a write by name
	 * or an include the package cannot follow ran, whether PHP's `$argc` and `$argv` are there.
	 *
	 * @return list<string>
	 */
	private function scopeFlags(IncludeGraph $graph): array
	{
		$flags = $graph->getOnceTargets();
		$added = [];
		foreach ($graph->getFiles() as $file) {
			if ($graph->getSitesIn($file) === [] && !$graph->isIncludeOnly($file)) {
				continue;
			}

			$facts = $this->facts->of($file);
			if ($facts['byName']) {
				$added[OnceFlags::Unresolved] = true;
			}

			foreach ($this->cliArgumentsVariablesRegistered ? $facts['arguments'] : [] as $name) {
				$added[OnceFlags::argument($name)] = true;
			}
		}

		ksort($added);
		foreach (array_keys($added) as $flag) {
			if (!in_array($flag, $flags, true)) {
				$flags[] = $flag;
			}
		}

		return $flags;
	}

	/**
	 * @return array<string, array<string, true>> what each file outside the analysed paths that is not followed writes:
	 *     the outputs its header declares
	 */
	private function foreignOutputs(): array
	{
		assert($this->store !== null);
		$outputs = [];
		foreach ($this->store->getForeign() as $file => $foreign) {
			if ($foreign['notFollowed'] !== null) {
				$outputs[$file] = array_fill_keys(array_keys($foreign['outputs']), true);
			}
		}

		return $outputs;
	}

	/**
	 * @return array<string, array<string, true>> what each file outside the analysed paths that is not followed writes:
	 *     the outputs its header declares and what its code writes besides
	 */
	private function foreignWrites(bool $certain = false): array
	{
		assert($this->store !== null);
		$writes = $this->foreignOutputs();
		foreach (array_keys($writes) as $file) {
			foreach ($this->store->overwritesOf($file) as $name => [$isCertain]) {
				if ($isCertain || !$certain) {
					$writes[$file][$name] = true;
				}
			}
		}

		return $writes;
	}

	/**
	 * @return array<string, array<string, mixed>>
	 */
	private function declaredInputs(IncludeGraph $graph): array
	{
		$inputs = [];
		foreach ($graph->getFiles() as $file) {
			if ($graph->isIncludeOnly($file)) {
				$facts = $this->facts->of($file);
				$inputs[$file] = $this->headerTypes->inputs($file, $facts['header']) + $facts['optionals'];
			}
		}

		return $inputs;
	}

	/**
	 * @param array<string, Foreign> $foreign
	 * @return array<string, Signature> of each file whose header says what it throws or returns
	 */
	private function signatures(IncludeGraph $graph, array $foreign): array
	{
		$headers = [];
		foreach ($graph->getFiles() as $file) {
			$headers[$file] = $this->facts->of($file)['header'];
		}

		foreach ($foreign as $file => $outside) {
			if ($outside['notFollowed'] === OutsideFiles::Header) {
				$headers[$file] = $this->facts->ofOutside($file)['header'];
			}
		}

		$signatures = [];
		foreach ($headers as $file => $header) {
			$signature = $this->headerTypes->signature($file, $header);
			if ($signature !== null) {
				$signatures[$file] = $signature;
			}
		}

		return $signatures;
	}

	/**
	 * @param array<string, Foreign> $foreign
	 * @return array<string, true> the included files marked `@internal`, as far as their code is read
	 */
	private function internal(IncludeGraph $graph, array $foreign): array
	{
		$internal = [];
		foreach ($graph->getFiles() as $file) {
			foreach ($graph->getSitesIn($file) as $site) {
				foreach ($site->targets ?? [] as $target) {
					$isRead = !isset($foreign[$target])
						|| in_array($foreign[$target]['notFollowed'], [null, OutsideFiles::Header], true);
					if ($isRead && $this->facts->of($target)['internal']) {
						$internal[$target] = true;
					}
				}
			}
		}

		ksort($internal);

		return $internal;
	}

	/**
	 * Whether code outside the analysis may include the file, knowing of it what its header says.
	 */
	private function isShared(string $file): bool
	{
		if (!$this->packages->isOpen()) {
			return false;
		}

		$facts = $this->facts->of($file);

		return $facts['header'] !== null && !$facts['internal'];
	}

	/**
	 * @param list<string> $order
	 * @return array<string, array<string, Clobber>>
	 */
	private function clobbered(array $order): array
	{
		$clobbered = [];
		foreach ($order as $file) {
			$facts = $this->facts->of($file);
			foreach (ScopeVariables::names(array_diff_key($facts['clobbered'], $facts['outputs'])) as $name) {
				$clobbered[$file][$name] = [
					'byName' => $facts['writes'] === null,
					'written' => $this->writes[$file] === null || isset($this->writes[$file][$name]),
				];
			}
		}

		return $clobbered;
	}

	/**
	 * What each file, or what it includes at its top level, writes only where a header declares it as an output.
	 *
	 * @param list<string> $order
	 * @return array<string, list<string>>
	 */
	private function declaredWrites(IncludeGraph $graph, array $order): array
	{
		$declared = $this->foreignOutputs();
		$undeclared = [];
		foreach ($this->foreignWrites() as $file => $writes) {
			$undeclared[$file] = array_diff_key($writes, $declared[$file]);
		}

		$covered = [];
		foreach ($order as $file) {
			$facts = $this->facts->of($file);
			$declared[$file] = array_fill_keys(array_keys($facts['outputs']), true);
			$written = $facts['assigns'] + $facts['unsets'];
			foreach ($this->memo[$file] ?? [] as $walked) {
				$written += array_fill_keys($walked['typedWrites'], true);
			}

			$undeclared[$file] = $facts['writes'] === null ? null : array_diff_key($written, $declared[$file]);
			// What an included file writes is declared by the file including it too.
			foreach ($graph->getSitesIn($file) as $site) {
				$covered[$file][$site->position] = $declared[$file];
			}
		}

		$declared = self::closeOverIncludes($graph, $order, $declared);
		$undeclared = self::closeOverIncludes($graph, $order, $undeclared, $covered);
		$names = [];
		foreach ($order as $file) {
			$names[$file] = $declared[$file] === null || $undeclared[$file] === null
				? []
				: self::sortedNames(array_diff_key($declared[$file], $undeclared[$file])) ?? [];
		}

		return $names;
	}

	/**
	 * What each file, or what it includes at its top level, writes.
	 *
	 * @param list<string> $order
	 * @return array{array<string, array<string, true>|null>, array<string, array<string, true>>} what it may write,
	 *     syntactically and as PHPStan's walks saw it (a by-reference argument), and what it writes on every path back
	 *     to its includer (closed over the include statements before any possible return whose files certainly run
	 *     there); of a file outside the analysed paths described by its header, the outputs that declares and what its
	 *     code writes
	 */
	private function writtenByFiles(IncludeGraph $graph, array $order): array
	{
		$typed = [];
		$writes = $this->foreignWrites();
		$certain = $this->foreignWrites(true);
		foreach ($order as $file) {
			$typed[$file] = [];
			$certain[$file] = $this->facts->of($file)['certain']['writes'];
			foreach ($this->memo[$file] ?? [] as $walked) {
				foreach ($walked['typedWrites'] as $name) {
					$typed[$file][$name] = true;
				}

				foreach ($walked['typedCertain'] as $name) {
					$certain[$file][$name] = true;
				}
			}
		}

		$typed = self::closeOverIncludes($graph, $order, $typed);
		foreach ($order as $file) {
			$writes[$file] = $this->ownWrites[$file] === null ? null : $this->ownWrites[$file] + ($typed[$file] ?? []);
		}

		$included = [];
		foreach (array_reverse($order) as $file) {
			$facts = $this->facts->of($file);
			foreach ($graph->getSitesIn($file) as $index => $site) {
				if (
					!isset($facts['certain']['includes'][$site->line])
					|| $site->inFunction
					|| $site->targets === null
					|| $site->targets === []
					|| array_diff_key(array_flip($site->targets), $certain) !== []
					// A _once include runs for certain only where the target has no other include site.
					|| ($site->isOnce() && array_intersect($site->targets, $this->onceTargets) !== [])
					|| $this->pathResolver->missing(PathExpressions::decode($facts['sites'][$index][4]), $file) !== []
				) {
					continue;
				}

				$included[$file][] = $site->targets;
			}
		}

		do {
			$changed = false;
			foreach ($included as $file => $sites) {
				foreach ($sites as $targets) {
					$runs = $certain[array_shift($targets)];
					foreach ($targets as $target) {
						$runs = array_intersect_key($runs, $certain[$target]);
					}

					$merged = $certain[$file] + $runs;
					if (count($merged) !== count($certain[$file])) {
						$certain[$file] = $merged;
						$changed = true;
					}
				}
			}
		} while ($changed);

		return [$writes, $certain];
	}

	/**
	 * @param array<string, true>|null $names
	 * @return list<string>|null
	 */
	private static function sortedNames(?array $names): ?array
	{
		if ($names === null) {
			return null;
		}

		$sorted = ScopeVariables::names($names);
		sort($sorted);

		return $sorted;
	}

	/**
	 * The files outside the analysed paths the graph's sites include, those that are followed too.
	 *
	 * @return array<string, Foreign>
	 */
	private function foreign(IncludeGraph $graph): array
	{
		$foreign = [];
		$this->foreignHashes = [];
		foreach ($graph->getFiles() as $file) {
			foreach ($graph->getSitesIn($file) as $site) {
				foreach ($site->targets ?? [] as $target) {
					if (isset($this->analysed[$target]) || isset($foreign[$target])) {
						continue;
					}

					$this->foreignHashes[$target] = $this->sources->hashOf($target);
					$notFollowed = $this->outsideFiles->notFollowed($target);
					$facts = $notFollowed === OutsideFiles::Header ? $this->facts->ofOutside($target) : null;
					$optionals = $facts !== null ? $this->headerTypes->outputs($target, $facts['optionals']) : [];
					$inputs = $facts !== null
						? $this->headerTypes->inputs($target, $facts['header']) + $optionals
						: [];
					$outputs = $facts !== null ? $this->headerTypes->outputs($target, $facts['outputs']) : [];
					$foreign[$target] = [
						'notFollowed' => $notFollowed,
						'through' => null,
						'header' => $inputs,
						'optional' => array_keys($optionals),
						'outputs' => $outputs,
						'overwrites' => $facts !== null ? self::overwrites($facts, $inputs, $outputs) : [],
						'clobbered' => $facts !== null ? $facts['clobbered'] : [],
					];
				}
			}
		}

		ksort($foreign);
		foreach (array_keys($foreign) as $file) {
			$foreign[$file]['through'] = $this->notFollowedThrough($graph, $file, $foreign);
		}

		return $foreign;
	}

	/**
	 * What the top level of the file writes besides the variables its header names, and those it says are clobbered.
	 *
	 * @param Facts $facts
	 * @param array<string, mixed> $inputs
	 * @param array<string, mixed> $outputs
	 * @return array<string, Overwrite>
	 */
	private static function overwrites(array $facts, array $inputs, array $outputs): array
	{
		$overwrites = [];
		foreach (array_keys(array_diff_key($facts['clobbered'], $outputs)) as $name) {
			$overwrites[$name] = [true, true, true];
		}

		$declared = $inputs + $outputs + $overwrites;
		foreach (self::sortedNames(array_diff_key($facts['assigns'] + $facts['unsets'], $declared)) ?? [] as $name) {
			if ($name !== 'this' && !in_array($name, Scope::SUPERGLOBAL_VARIABLES, true)) {
				$overwrites[$name] = [
					isset($facts['certain']['writes'][$name]),
					isset($facts['defines'][$name]) || !isset($facts['unsets'][$name]),
					isset($facts['unsets'][$name]),
				];
			}
		}

		return $overwrites;
	}

	/**
	 * The first place where what a followed file outside the analysed paths does is not known: an include of its own, or
	 * of such a file it includes.
	 *
	 * @param array<string, Foreign> $foreign
	 * @return array{NotFollowed|null, string}|null why with the file not followed, null with the file whose
	 *     include cannot be resolved
	 */
	private function notFollowedThrough(IncludeGraph $graph, string $file, array $foreign): ?array
	{
		$seen = [$file => true];
		$left = [$file];
		while ($left !== []) {
			$current = array_shift($left);
			foreach ($graph->getSitesIn($current) as $site) {
				if ($site->targets === null) {
					return [null, $current];
				}

				foreach ($site->targets as $target) {
					if (isset($seen[$target]) || !isset($foreign[$target])) {
						continue;
					}

					$seen[$target] = true;
					$notFollowed = $foreign[$target]['notFollowed'];
					if ($notFollowed === null) {
						$left[] = $target;
					} elseif ($notFollowed !== OutsideFiles::Nothing && $notFollowed !== OutsideFiles::Header) {
						return [$notFollowed, $target];
					}
				}
			}
		}

		return null;
	}

	/**
	 * The entry points, each walked once; every context they reach is walked on the way. Then, in include order, the
	 * included files no walk reached, as entry points.
	 *
	 * @param list<string> $order
	 * @return array<string, array<string, true>>
	 */
	private function walkPages(IncludeGraph $graph, array $order): array
	{
		$pages = [];
		foreach ($order as $file) {
			if (!$this->isIncludeOnly($graph, $file)) {
				$pages[] = $file;
			}
		}

		$real = $this->collect($this->runJobs($graph, $pages, null));
		foreach ($order as $file) {
			if (!$this->isIncludeOnly($graph, $file) || isset($real[$file])) {
				continue;
			}

			foreach ($this->collect([$file => $this->job($file, [], false)]) as $reached => $contexts) {
				$real[$reached] = ($real[$reached] ?? []) + $contexts;
			}
		}

		return $real;
	}

	/**
	 * @param list<string> $order
	 * @param array<string, array<string, true>> $real
	 * @return array<string, Variables>
	 */
	private function unionEntries(IncludeGraph $graph, array $order, array $real): array
	{
		$types = [];
		$areCertain = [];
		foreach ($order as $file) {
			$types[$file] = [];
			if (!$this->isIncludeOnly($graph, $file) || !isset($real[$file])) {
				continue;
			}

			$contexts = array_keys($real[$file]);
			sort($contexts);
			$descriptions = [];
			$certainIn = [];
			foreach ($contexts as $context) {
				foreach ($this->memo[$file][$context]['entry'] as $name => [$description, $certain]) {
					$descriptions[$name][$description] = true;
					$certainIn[$name] = ($certainIn[$name] ?? 0) + (int) $certain;
				}
			}

			foreach ($descriptions as $name => $described) {
				$types[$file][$name] = array_map('strval', array_keys($described));
				$areCertain[$file][$name] = $certainIn[$name] === count($contexts);
			}
		}

		$this->unions->prepare($types);
		$entries = [];
		foreach ($types as $file => $variables) {
			$entry = [];
			foreach ($variables as $name => $descriptions) {
				$entry[$name] = [$this->unions->of($descriptions), $areCertain[$file][$name]];
			}

			ksort($entry);
			$entries[$file] = $entry;
		}

		return $entries;
	}

	/**
	 * The included files with the union of their contexts, the entry PHPStan analyses them with.
	 *
	 * @param list<string> $order
	 * @param array<string, Variables> $entries
	 */
	private function walkUnions(array $order, array $entries): void
	{
		$files = [];
		foreach ($order as $file) {
			if (!isset($this->memo[$file][self::contextOf($entries[$file])])) {
				$files[] = $file;
			}
		}

		$this->collect($this->runJobs(null, $files, $entries));
	}

	/**
	 * Runs the jobs the walk cache answers whole in the main process, the others in workers, no more of them than there
	 * are of those jobs.
	 *
	 * @param IncludeGraph|null $graph null where what the files include is walked already
	 * @param list<string> $files
	 * @param array<string, Variables>|null $entries
	 * @return array<string, Job>
	 */
	private function runJobs(?IncludeGraph $graph, array $files, ?array $entries): array
	{
		$this->jobEntries = $entries;
		$this->returned = [];
		$cached = [];
		$left = [];
		$this->lookUpOnly = true;
		try {
			foreach ($files as $file) {
				$hits = $this->hits;
				try {
					$cached[$file] = $this->runJob($file);
				} catch (WalkNotCached $e) {
					$this->hits = $hits;
					$left[] = $file;
				}
			}
		} finally {
			$this->lookUpOnly = false;
		}

		/** @var array<string, Job> $walked */
		$walked = $this->workers->run(BuildJob::Walk, $left, fn (): array => $this->state(), $graph);
		$jobs = [];
		foreach ($files as $file) {
			$jobs[$file] = $cached[$file] ?? $walked[$file];
		}

		return $jobs;
	}

	/**
	 * @param list<string> $order
	 * @param array<string, Variables> $entries
	 * @param array<string, array<string, true>> $real
	 */
	private function assemble(IncludeGraph $graph, array $order, array $entries, array $real): void
	{
		[$writes, $certainWrites] = $this->writtenByFiles($graph, $order);
		$lastWrites = $this->lastWrites($graph, $order, $writes, $certainWrites);
		$declaredWrites = $this->declaredWrites($graph, $order);
		$store = $this->store;
		assert($store instanceof SummaryStore);
		foreach ($order as $file) {
			$own = $this->memo[$file][self::contextOf($entries[$file])];
			$contexts = [];
			foreach ($this->memo[$file] as $context => $walked) {
				$contexts[$context] = $walked['result'];
			}

			ksort($contexts);
			$reads = $this->reads[$file];
			if ($reads !== null) {
				$reads = array_keys($reads);
				sort($reads);
			}

			$header = [];
			$opaqueReads = [];
			$removableTags = [];
			$global = $own['header'] !== [] && $this->mayRunAtTopLevel($graph, $file);
			foreach ($own['header'] as $name => [$description, $line]) {
				$array = !$this->descriptions->resolve($description)->isArray()->no();
				[$read, $opaqueRead] = $this->headerRead($graph, $file, $name, $array, $global);
				$header[$name] = [$description, $line, $read];
				if ($opaqueRead !== null) {
					$opaqueReads[$name] = $opaqueRead;
				} elseif (
					!$read
					&& $this->isTagRemovable(
						$graph,
						$file,
						$name,
						$own['outputs'],
						$writes[$file],
						count($own['header']) > 1 || $store->clobberedBy($file) !== [],
						isset($certainWrites[$file][$name]) || ($entries[$file][$name][1] ?? false),
					)
				) {
					$removableTags[] = $name;
				}
			}

			$store->put($file, new FileSummary(
				$entries[$file],
				isset($real[$file]) && $own['included'] && $this->isIncludeOnly($graph, $file),
				$own['result']['exit'],
				$own['result']['includeType'],
				$header,
				$reads,
				$contexts,
				$own['outputs'],
				$own['invalidOutputs'],
				self::sortedNames($writes[$file]),
				self::sortedNames($certainWrites[$file]) ?? [],
				$this->facts->of($file)['outputs'],
				$own['result']['requires'],
				$own['optional'],
				$this->facts->of($file)['optionals'],
				$lastWrites[$file] ?? [],
				$own['result']['ends'],
				$declaredWrites[$file],
				$opaqueReads,
				$removableTags,
				$own['result']['touched'],
			));
		}
	}

	/**
	 * Whether no file has a new finding when the header no longer declares the variable nothing reads.
	 *
	 * @param array<string, mixed> $outputs
	 * @param array<string, true>|null $writes
	 * @param bool $others whether the header declares another variable too, so that the file keeps a header
	 * @param bool $defined whether an includer has the variable after the file on every path
	 */
	private function isTagRemovable(
		IncludeGraph $graph,
		string $file,
		string $name,
		array $outputs,
		?array $writes,
		bool $others,
		bool $defined
	): bool
	{
		assert($this->store !== null);
		if (
			($writes === null || isset($writes[$name]))
			&& !isset($outputs[$name])
			&& ($outputs !== [] || $others || (!$defined && $graph->getSitesOf($file) !== []))
		) {
			return false;
		}

		// Without a variable the doc comment is no header, and its @throws and @return say nothing.
		if ($this->store->signatureOf($file) !== null && $outputs === [] && !$others) {
			return false;
		}

		return !$this->isPassedOn($graph, $file, $name) && !$this->marksBootstrap($graph, $file, $name);
	}

	/**
	 * Whether a file it includes at its top level declares the variable too.
	 */
	private function isPassedOn(IncludeGraph $graph, string $file, string $name): bool
	{
		$seen = [];
		$left = [$file];
		while ($left !== []) {
			$current = array_pop($left);
			if (isset($seen[$current])) {
				continue;
			}

			$seen[$current] = true;
			if (!$this->declaresInputs($current)) {
				continue;
			}

			$facts = $this->facts->of($current);
			$inputs = $current !== $file
				? $this->headerTypes->inputs($current, $facts['header']) + $facts['optionals']
				: [];
			if (isset($inputs[$name])) {
				return true;
			}

			foreach ($graph->getSitesIn($current) as $site) {
				if (!$site->inFunction && !isset($facts['assignedBefore'][$site->position][$name])) {
					array_push($left, ...$site->targets ?? []);
				}
			}
		}

		return false;
	}

	/**
	 * Whether an include of the file, or of one including it, may be a bootstrap include only while the variable, which
	 * the including code assigns before it, counts as read (`variableDefinedByInclude`).
	 */
	private function marksBootstrap(IncludeGraph $graph, string $file, string $name): bool
	{
		assert($this->store !== null);
		$reach = $this->store->getIncludeReach();
		$seen = [];
		$left = [$file];
		while ($left !== []) {
			$current = array_pop($left);
			if (isset($seen[$current])) {
				continue;
			}

			$seen[$current] = true;
			// The include of a file declaring an output is none.
			$writes = $this->facts->of($current)['outputs'] === [] ? $this->writes[$current] : [];
			foreach ($graph->getSitesOf($current) as $site) {
				if (!$site->inFunction) {
					$left[] = $site->file;
				}

				$facts = $this->facts->of($site->file);
				if (
					$writes === []
					|| ($facts['mentions'] !== null && !isset($facts['mentions'][$name]) && !$site->inFunction)
				) {
					continue;
				}

				if ($writes === null || $site->inFunction || $facts['dynamicReads'] !== []) {
					return true;
				}

				$readAfter = $facts['values'];
				foreach ($graph->getSitesIn($site->file) as $later) {
					foreach ($later->targets ?? [] as $target) {
						$readAfter += array_fill_keys($reach->undeclaredFirstReads($target), true);
					}
				}

				// The variable itself is one the includer has, or a finding whatever the header says.
				if (array_intersect_key($writes, array_diff_key($readAfter, [$name => true])) !== []) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Whether the file, or a file it includes, reads its variable, and the first place that may where none is known to.
	 * What runs in a function reads the variable as a global.
	 *
	 * @param bool $array whether the variable may hold an array
	 * @param bool $global whether the file's variables may be globals
	 * @return array{bool, OpaqueRead|null}
	 */
	private function headerRead(IncludeGraph $graph, string $file, string $name, bool $array, bool $global): array
	{
		$opaque = [];
		$seen = [];
		$left = [[$file, false, $file]];
		while ($left !== []) {
			[$current, $inFunction, $from] = array_pop($left);
			if (isset($seen[$current][(int) $inFunction])) {
				continue;
			}

			$seen[$current][(int) $inFunction] = true;
			$facts = $this->facts->of($current);
			if (self::reads($facts, $name, $inFunction, $global)) {
				return [true, null];
			}

			$included = $current !== $file;
			$uses = $this->usesByName($current, $name, $inFunction, $array, $global);
			if ($uses === null) {
				return [true, null];
			}

			foreach ($uses as $position => $what) {
				$opaque[] = [$included, $current, $position, $inFunction, $what, null, true];
			}

			// What its functions include is not followed.
			foreach (isset($this->analysed[$current]) || !$global ? [] : $facts['sites'] as $site) {
				if ($site[2]) {
					$opaque[] = [$included, $from, $site[5], true, null, $current, true];
				}
			}

			foreach ($graph->getSitesIn($current) as $site) {
				$siteInFunction = $inFunction || $site->inFunction;
				if ($siteInFunction ? !$global : isset($facts['assignedBefore'][$site->position][$name])) {
					continue;
				}

				if ($site->targets === null) {
					$opaque[] = [$included, $current, $site->position, $siteInFunction, null, null, true];
				}

				foreach ($site->targets ?? [] as $target) {
					if (array_key_exists($target, $this->reads)) {
						$left[] = [$target, $siteInFunction, $current];

						continue;
					}

					$read = $this->outsideRead($target, $name, $siteInFunction, $array, $global);
					if ($read === true) {
						return [true, null];
					}

					if ($read !== false) {
						[$what, $asGlobal, $valid] = $read;
						$opaque[] = [$included, $current, $site->position, $asGlobal, $what, $target, $valid];
					}
				}
			}
		}

		if ($opaque === []) {
			return [false, null];
		}

		sort($opaque);
		[, $where, , $asGlobal, $what, $outside, $valid] = $opaque[0];

		return [
			false,
			['file' => $where, 'byName' => $what, 'global' => $asGlobal, 'outside' => $outside, 'valid' => $valid],
		];
	}

	/**
	 * Whether the file names the variable where it reads it.
	 *
	 * @param Facts $facts
	 * @param bool $inFunction whether a function includes the file: it then reads the variable only as a global
	 * @param bool $global whether the file's variables may be globals
	 */
	private static function reads(array $facts, string $name, bool $inFunction, bool $global): bool
	{
		return $inFunction
			? isset($facts['globals'][$name])
			: isset($facts['values'][$name]) && ($global || !isset($facts['onlyGlobals'][$name]));
	}

	/**
	 * Whether a file that is not followed reads its includer's variable: by its header where that describes the scope
	 * including it, by its own code in a function, where it has none by its tokens.
	 *
	 * @return bool|array{string|null, bool, bool} where it may, the first use by name that does (null for an include),
	 *     whether as a global and whether the file parses
	 */
	private function outsideRead(string $file, string $name, bool $inFunction, bool $array, bool $global)
	{
		assert($this->store !== null);
		$notFollowed = $this->store->foreign($file)['notFollowed'] ?? OutsideFiles::Nothing;
		if ($notFollowed === OutsideFiles::Nothing) {
			return false;
		}

		if ($notFollowed === OutsideFiles::Invalid) {
			return [null, $inFunction, false];
		}

		if ($notFollowed !== OutsideFiles::Header) {
			$read = $this->excludedCode->mayRead($file, $name);

			return is_array($read) ? [$read[0], $inFunction, $read[1]] : $read;
		}

		$facts = $this->facts->ofOutside($file);

		if (self::reads($facts, $name, $inFunction, $global)) {
			return true;
		}

		if (!$inFunction) {
			assert($facts['header'] !== null);

			return isset($this->headerTypes->declared($facts['header'])[$name]);
		}

		$opaque = [];
		foreach ($this->usesByName($file, $name, true, $array, $global) ?? [] as $position => $what) {
			$opaque[$position] = [$what, true, true];
		}

		foreach ($facts['sites'] as [, , , , , $position]) {
			$opaque[$position] = [null, true, true];
		}

		ksort($opaque);

		return array_shift($opaque) ?? false;
	}

	/**
	 * Whether the file may have a header that counts.
	 */
	private function declaresInputs(string $file): bool
	{
		assert($this->store !== null);
		$foreign = $this->store->foreign($file);

		return $foreign === null || $foreign['notFollowed'] === OutsideFiles::Header;
	}

	/**
	 * What of the file may read the variable by a name that is not known, by position.
	 *
	 * @return array<int, string>|null null where a known name reads it
	 */
	private function usesByName(string $file, string $name, bool $inFunction, bool $array, bool $global): ?array
	{
		$uses = [];
		foreach ($this->facts->of($file)[$inFunction ? 'dynamicGlobals' : 'dynamicReads'] as $position => $use) {
			if (
				($use['global'] && !$global)
				|| ($use['arrays'] && !$array)
				|| ($use['of'] !== null && !in_array($name, $use['of'], true))
				|| isset($use['assigned'][$name])
			) {
				continue;
			}

			$reads = $this->readsByName($file, $use['keys'], $name);
			if ($reads === true) {
				return null;
			}

			if ($reads === null) {
				$uses[$position] = $use['what'];
			}
		}

		return $uses;
	}

	/**
	 * Whether a use by name reads the variable, by the names its expressions have in the file's walks.
	 *
	 * @param list<string> $keys
	 * @return bool|null null where it may
	 */
	private function readsByName(string $file, array $keys, string $name): ?bool
	{
		$known = $keys !== [];
		foreach ($keys as $key) {
			$seen = false;
			foreach ($this->memo[$file] ?? [] as $walked) {
				if (!array_key_exists($key, $walked['names'])) {
					continue;
				}

				$seen = true;
				$names = $walked['names'][$key];
				if ($names === null) {
					$known = false;
				} elseif (in_array($name, $names, true)) {
					return true;
				}
			}

			$known = $known && $seen;
		}

		return $known ? false : null;
	}

	/**
	 * Whether the file's variables may be the globals: nothing includes it, or an include at the top level of such a file.
	 */
	private function mayRunAtTopLevel(IncludeGraph $graph, string $file): bool
	{
		$seen = [];
		$left = [$file];
		while ($left !== []) {
			$current = array_pop($left);
			if (isset($seen[$current])) {
				continue;
			}

			$seen[$current] = true;
			if (!$this->isIncludeOnly($graph, $current)) {
				return true;
			}

			foreach ($graph->getSitesOf($current) as $site) {
				if (!$site->inFunction) {
					$left[] = $site->file;
				}
			}
		}

		return false;
	}

	/**
	 * The names each file may write for an includer whose header declares them, directly or through the files
	 * including it at their top level: the walks keep the types such a name is assigned on each line.
	 *
	 * @param list<string> $order
	 * @return array<string, array<string, true>>
	 */
	private function lineNames(IncludeGraph $graph, array $order): array
	{
		$needed = [];
		do {
			$changed = false;
			foreach ($order as $file) {
				$names = $this->facts->of($file)['outputs'] + ($this->inputs[$file] ?? []) + ($needed[$file] ?? []);
				if ($names === []) {
					continue;
				}

				foreach ($graph->getSitesIn($file) as $site) {
					if ($site->inFunction) {
						continue;
					}

					foreach ($site->targets ?? [] as $target) {
						foreach ($names as $name => $_) {
							if (!isset($needed[$target][$name])) {
								$needed[$target][$name] = true;
								$changed = true;
							}
						}
					}
				}
			}
		} while ($changed);

		return $needed;
	}

	/**
	 * @param array<string, array<int, list<Type>>> $lineTypes
	 * @return array<string, array<int, string>>
	 */
	private function describedLines(array $lineTypes): array
	{
		$described = [];
		ksort($lineTypes);
		foreach ($lineTypes as $name => $lines) {
			ksort($lines);
			foreach ($lines as $line => $types) {
				$described[$name][$line] = $this->descriptions->describe(TypeCombinator::union(...$types));
			}
		}

		return $described;
	}

	/**
	 * The type a file's walks assign a name on a line, in every context.
	 *
	 * @return string|null null where no walk saw a typed write there
	 */
	private function lineType(string $file, string $name, int $line): ?string
	{
		$types = [];
		foreach ($this->memo[$file] ?? [] as $walked) {
			if (isset($walked['lineTypes'][$name][$line])) {
				$types[] = $this->descriptions->resolve($walked['lineTypes'][$name][$line]);
			}
		}

		return $types === [] ? null : $this->descriptions->describe(TypeCombinator::union(...$types));
	}

	/**
	 * The last writes of each file, at its top level, of the outputs its includers declare (transitively, for a file
	 * included by such a file at its top level).
	 *
	 * @param list<string> $order
	 * @param array<string, array<string, true>|null> $writes
	 * @param array<string, array<string, true>> $certainWrites
	 * @return array<string, array<string, list<array{list<string>, string|null}>>> per file and name the writes that
	 *     may be the last on a path back to the includer, each with the files an include there runs that may write it
	 *     (none for the file's own write) and the type it assigns
	 */
	private function lastWrites(IncludeGraph $graph, array $order, array $writes, array $certainWrites): array
	{
		$needed = [];
		do {
			$changed = false;
			foreach ($order as $file) {
				$names = $this->facts->of($file)['outputs'] + ($this->inputs[$file] ?? []) + ($needed[$file] ?? []);
				if ($names === []) {
					continue;
				}

				foreach ($graph->getSitesIn($file) as $site) {
					if ($site->inFunction) {
						continue;
					}

					foreach ($site->targets ?? [] as $target) {
						foreach ($names as $name => $_) {
							if (
								!isset($needed[$target][$name])
								&& array_key_exists($target, $writes)
								&& ($writes[$target] === null || isset($writes[$target][$name]))
							) {
								$needed[$target][$name] = true;
								$changed = true;
							}
						}
					}
				}
			}
		} while ($changed);

		$last = [];
		foreach ($needed as $file => $names) {
			$sites = [];
			foreach ($graph->getSitesIn($file) as $site) {
				if (!$site->inFunction && $site->targets !== null && $site->targets !== []) {
					$sites[$site->line] ??= $site;
				}
			}

			$events = $this->facts->of($file)['writeLines'];
			foreach ($names as $name => $_) {
				$at = [];
				foreach ($events as [$line, $written, $replaces]) {
					if ($written === $name) {
						$at = $replaces ? [] : $at;
						$at[$line] = null;
					} elseif ($written === null && isset($sites[$line])) {
						$targets = [];
						$every = $replaces && !$sites[$line]->isOnce();
						foreach ($sites[$line]->targets ?? [] as $target) {
							$every = $every && isset($certainWrites[$target][$name]);
							if (
								array_key_exists($target, $writes)
								&& ($writes[$target] === null || isset($writes[$target][$name]))
							) {
								$targets[] = $target;
							}
						}

						if ($targets !== []) {
							$at = $every ? [] : $at;
							$at[$line] = $targets;
						}
					}
				}

				foreach ($at as $line => $targets) {
					$write = $targets === null ? [[], $this->lineType($file, $name, $line)] : [$targets, null];
					if (!in_array($write, $last[$file][$name] ?? [], true)) {
						$last[$file][$name][] = $write;
					}
				}
			}
		}

		return $last;
	}

	/**
	 * @param list<string> $order
	 * @param array<string, array<int, list<string>>> $scopeTargets
	 * @return array<string, array<int, list<string>>>
	 */
	private function foundTargets(IncludeGraph $graph, array $order, array $scopeTargets): array
	{
		$next = $scopeTargets;
		foreach ($order as $file) {
			$unresolved = [];
			foreach ($graph->getSitesIn($file) as $site) {
				if ($site->targets === null || isset($scopeTargets[$file][$site->line])) {
					$unresolved[$site->line] = true;
				}
			}

			foreach ($this->memo[$file] ?? [] as $walked) {
				foreach ($walked['resolved'] as $line => $targets) {
					if (isset($unresolved[$line])) {
						$next[$file][$line] = array_values(
							array_unique(array_merge($next[$file][$line] ?? [], $targets)),
						);
						sort($next[$file][$line]);
					}
				}
			}
		}

		ksort($next);

		return $next;
	}

	/**
	 * @param array<string, Job> $jobs
	 * @return array<string, array<string, true>>
	 */
	private function collect(array $jobs): array
	{
		$reached = [];
		foreach ($jobs as $job) {
			foreach ($job['contexts'] as [$file, $context, $walked, $reaches]) {
				$this->memo[$file][$context] ??= $walked;
				$this->reaches[$file][$context] ??= $reaches;
				$reached[$file][$context] = true;
			}

			foreach ($job['walks'] as $file => $count) {
				$this->walks[$file] = ($this->walks[$file] ?? 0) + $count;
			}

			$this->hits += $job['hits'];
		}

		return $reached;
	}

	/**
	 * Walks a file in the process the workers give it.
	 *
	 * @param Variables $entry
	 * @return Job every context the walk reached but those an earlier job of this process returned
	 */
	private function job(string $file, array $entry, bool $included): array
	{
		$walks = $this->walks;
		$hits = $this->hits;
		$this->touched = [];
		$this->consuming[] = [];
		try {
			$this->context($file, $entry, self::contextOf($entry), $included);
		} finally {
			array_pop($this->consuming);
		}

		$reached = $this->takeTouched();
		$walked = [];
		foreach ($this->walks as $walkedFile => $count) {
			if ($count > ($walks[$walkedFile] ?? 0)) {
				$walked[$walkedFile] = $count - ($walks[$walkedFile] ?? 0);
			}
		}

		// The main process counts its own walks when it collects the jobs.
		$this->walks = $walks;
		$hitsNow = $this->hits - $hits;
		$this->hits = $hits;

		return ['contexts' => $reached, 'walks' => $walked, 'hits' => $hitsNow];
	}

	/**
	 * @return list<array{string, string, Context, Reached}>
	 */
	private function takeTouched(): array
	{
		$touched = array_diff_key($this->touched, $this->returned);
		$this->touched = [];
		foreach ($touched as $key => $_) {
			$this->returned[$key] = true;
		}

		return array_values($touched);
	}

	/**
	 * @param Variables $entry
	 * @return Result|null
	 */
	private function resolve(string $target, array $entry, string $context): ?array
	{
		if (!isset($this->summarized[$target])) {
			$store = $this->store;
			assert($store instanceof SummaryStore);

			return $store->foreignResult($target);
		}

		$walked = $this->context($target, $entry, $context, true);

		return $walked !== null ? $walked['result'] : null;
	}

	/**
	 * @param Variables $entry
	 * @return Context|null
	 */
	private function context(string $file, array $entry, string $context, bool $included): ?array
	{
		$walked = $this->memo[$file][$context] ?? null;
		if ($walked === null) {
			// A file the walk is in: an include only a path the scope resolves closes a cycle the graph does not know yet.
			if (isset($this->walking[$file])) {
				return null;
			}

			$this->walking[$file] = true;
			try {
				[$walked, $reaches] = $this->lockedWalks->run(
					fn (): array => $this->lookUpOrWalk($file, $entry, $included),
				);
			} finally {
				unset($this->walking[$file]);
			}

			$this->memo[$file][$context] = $walked;
			$this->reaches[$file][$context] = $reaches;
		} else {
			// A context found before, in a job whose contexts may not have been taken (a lookup that stopped at a walk).
			$this->touchReached($file, $context);
		}

		$this->touched[$file . "\0" . $context] = [$file, $context, $walked, $this->reaches[$file][$context] ?? []];
		$last = count($this->consuming) - 1;
		if ($last >= 0) {
			$this->consuming[$last][$file . "\0" . $context] = [$file, $entry, $context, $walked['digest']];
		}

		return $walked;
	}

	private function touchReached(string $file, string $context): void
	{
		foreach ($this->reaches[$file][$context] ?? [] as [$target, $targetContext]) {
			$key = $target . "\0" . $targetContext;
			$walked = $this->memo[$target][$targetContext] ?? null;
			if (isset($this->touched[$key]) || $walked === null) {
				continue;
			}

			$this->touched[$key] = [$target, $targetContext, $walked, $this->reaches[$target][$targetContext] ?? []];
			$this->touchReached($target, $targetContext);
		}
	}

	/**
	 * @param Variables $entry
	 * @return array{Context, Reached}
	 */
	private function lookUpOrWalk(string $file, array $entry, bool $included): array
	{
		$cache = $this->cache;
		assert($cache instanceof WalkCache);
		$key = sha1(serialize([$this->graphDigest, $file, $this->keyParts[$file], $entry, $included]));
		$found = $this->lookUp($file, $key);
		if ($found !== null) {
			return $found;
		}

		if ($this->lookUpOnly) {
			throw new WalkNotCached();
		}

		$lock = $cache->lock($file, $key);
		try {
			// Walked by another process while this one waited.
			$found = $this->lookUp($file, $key);
			if ($found !== null) {
				return $found;
			}

			$this->consuming[] = [];
			try {
				$walked = $this->walk($file, $entry, $included);
			} finally {
				$consumed = array_values(array_pop($this->consuming) ?? []);
			}

			$cache->put($file, $key, $consumed, $walked);

			return [$walked, self::reached($consumed)];
		} finally {
			$cache->unlock($lock);
		}
	}

	/**
	 * @param array<int, list<string>> $resolved the targets a walk found by its scope, by line
	 */
	private static function areFiles(array $resolved): bool
	{
		foreach ($resolved as $targets) {
			foreach ($targets as $target) {
				if (!is_file($target)) {
					return false;
				}
			}
		}

		return true;
	}

	/**
	 * @return array{Context, Reached}|null
	 */
	private function lookUp(string $file, string $key): ?array
	{
		$cache = $this->cache;
		assert($cache instanceof WalkCache);
		foreach ($cache->get($file, $key) as $cached) {
			if (
				$this->dependencies->unchanged($cached['walk']['dependencies'])
				&& $this->stillValid($cached['consumed'])
				&& self::areFiles($cached['walk']['resolved'])
			) {
				$this->hits++;
				$cache->touch($file, $key);

				return [$cached['walk'], self::reached($cached['consumed'])];
			}
		}

		return null;
	}

	/**
	 * @param Consumed $consumed
	 * @return Reached
	 */
	private static function reached(array $consumed): array
	{
		$reached = [];
		foreach ($consumed as [$target, , $context]) {
			$reached[] = [$target, $context];
		}

		return $reached;
	}

	/**
	 * @param Consumed $consumed
	 */
	private function stillValid(array $consumed): bool
	{
		$this->consuming[] = [];
		try {
			foreach ($consumed as [$target, $entry, $context, $digest]) {
				$walked = isset($this->summarized[$target]) ? $this->context($target, $entry, $context, true) : null;
				if ($walked === null || $walked['digest'] !== $digest) {
					return false;
				}
			}

			return true;
		} finally {
			array_pop($this->consuming);
		}
	}

	/**
	 * @param Variables $entry
	 */
	private static function contextOf(array $entry): string
	{
		return sha1(serialize($entry));
	}

	/**
	 * @param Variables $entry
	 * @return Context
	 */
	private function walk(string $file, array $entry, bool $included): array
	{
		[$walked, $dependencies] = $this->dependencies->record(
			$file,
			fn (): array => $this->walkScript($file, $entry, $included),
		);

		return $walked + ['dependencies' => $dependencies];
	}

	/**
	 * @param Variables $entry
	 * @return array{WalkedScript, Dependencies|null}
	 */
	private function walkScript(string $file, array $entry, bool $included): array
	{
		$store = $this->store;
		assert($store instanceof SummaryStore);
		$this->walks[$file] = ($this->walks[$file] ?? 0) + 1;
		$nodes = $this->sources->parse($file);
		if (isset($this->pageSites[$file])) {
			$nodes = PageStatements::before($nodes, $this->pageSites[$file]);
		} elseif (!isset($this->analysed[$file])) {
			$nodes = PageStatements::withoutDeclarations($nodes);
		}

		$facts = $this->facts->of($file);
		$script = $facts['script'];
		// What the file or a file it includes at its top level may write; null: anything.
		$mayWrite = array_key_exists($file, $this->writes) ? $this->writes[$file] : $facts['writes'];
		$written = $facts['assigns'];
		$unset = $facts['unsets'];
		$outputs = $this->headerTypes->outputs($file, $facts['outputs']);
		$optionals = $this->headerTypes->outputs($file, $facts['optionals']);
		$optional = array_fill_keys(array_keys($optionals), true);
		$inputs = $this->headerTypes->inputs($file, $facts['header']) + $optionals;
		$temporaryHeader = [];
		foreach ($optionals as $name => [$description, $line]) {
			$temporaryHeader[$name] = [$description, $line, true];
		}

		$typedEntry = [];
		foreach ($entry as $name => [$description, $certain]) {
			$typedEntry[$name] = [$this->descriptions->resolve($description), $certain];
		}

		$flags = $store->flagsOf($file);
		$stored = $store->get($file);
		$store->put($file, new FileSummary(
			$entry,
			$included,
			[],
			'int',
			$temporaryHeader,
			null,
			[],
			[],
			[],
			[],
			[],
			[],
			[],
			array_keys($optional),
		));

		$resolved = [];
		$reads = [];
		$definitions = new OwnDefinitions();
		$names = [];
		$expressions = $facts['nameExpressions'];
		$settled = $facts['settled'];
		$typedWrites = [];
		$lineNames = $this->lineNames[$file] ?? [];
		$lineTypes = [];
		$certainArguments = $facts['certain']['arguments'];
		$tries = [];
		foreach (TopLevelTries::of($nodes, true) as [$position, $enclosing]) {
			$tries[$position] = $enclosing;
		}

		$stops = [];
		$ends = [];
		$returns = [];
		$reachesEnd = false;
		$entered = false;
		$base = null;
		$flow = null;
		$touched = [];
		try {
			$found = $this->nodeScopeResolver->processFileNodes(
				$nodes,
				$this->scopeFactory->create(ScopeContext::create($file)),
				function (
					Node $node,
					Scope $scope
				) use (
					$file,
					$flags,
					$written,
					$tries,
					$certainArguments,
					$lineNames,
					$included,
					$typedEntry,
					$optional,
					$definitions,
					$expressions,
					$settled,
					&$names,
					&$reads,
					&$resolved,
					&$typedWrites,
					&$lineTypes,
					&$ends,
					&$stops,
					&$returns,
					&$reachesEnd,
					&$entered,
					&$base,
					&$flow,
					&$touched
				): void {
					if ($expressions !== [] && $node instanceof Expr) {
						$this->nameRead($node, $scope, $file, $expressions, $settled, $names);
					}

					if ($node instanceof Include_) {
						if ($this->pathResolver->resolve($node->expr, $file) === null) {
							foreach ($this->pathResolver->resolve($node->expr, $file, $scope) ?? [] as $target) {
								$resolved[$node->getStartLine()][$target] = true;
							}
						}

						if ($scope->getFunction() === null && !$scope->isInAnonymousFunction()) {
							if ($included) {
								$this->readByIncluded(
									$node,
									$scope,
									$file,
									$typedEntry,
									$optional,
									$definitions,
									$reads,
								);
							}

							assert($scope instanceof DependencyTracker);
							$through = $this->includeEnds->of($node, $scope);
							foreach ($through ?? [] as $end) {
								if ($end === IncludeEnds::Exit) {
									$stops[$end] = true;
								}
							}

							$thrown = $through !== null ? IncludeEnds::thrownType($through) : null;
							if ($thrown !== null && !$thrown instanceof NeverType) {
								foreach (IncludeEnds::escaping(
									$thrown,
									$tries[$node->getStartFilePos()] ?? [],
								) as $class) {
									$stops[$class] = true;
								}
							}
						}

						return;
					}

					if ($scope->getFunction() !== null || $scope->isInAnonymousFunction()) {
						return;
					}

					if ($node instanceof InvalidateExprNode) {
						$object = $node->getExpr();
						while ($object instanceof Expr\PropertyFetch || $object instanceof Expr\ArrayDimFetch) {
							$object = $object->var;
						}

						if ($object instanceof Expr\Variable && is_string($object->name)) {
							$touched[$object->name] = true;
						}

						return;
					}

					// How a path may end where the file never returns: a throw no top-level catch takes, an exit.
					if ($node instanceof Expr\Throw_) {
						foreach (IncludeEnds::escaping(
							$scope->getType($node->expr),
							$tries[$node->getStartFilePos()] ?? [],
						) as $class) {
							$stops[$class] = true;
						}
					} elseif ($node instanceof Expr\Exit_) {
						$stops[IncludeEnds::Exit] = true;
					} elseif ($node instanceof Expr\CallLike) {
						$type = $scope->getType($node);
						if ($type instanceof NeverType && $type->isExplicit()) {
							$stops[IncludeEnds::Exit] = true;
						}
					}

					if (
						$included
						&& $node instanceof Expr\Variable
						&& is_string($node->name)
						&& !isset($optional[$node->name])
					) {
						$certain = RequirementRead::of($node, $node->name, $scope, $typedEntry, $this->onceTargets);
						if ($certain !== null) {
							$position = $node->getStartFilePos();
							$reads[] = [
								$node->name,
								$certain,
								$file,
								$this->facts->of($file)['readOrigins'][$position] ?? null,
								false,
							];
						}

						return;
					}

					// Certain only where the callee promises the write: the call and PHPStan's write-back of an argument in
					// the certain region, for the tracing core's scope tier, asked once the walk is done.
					if ($flow !== null && $node instanceof Expr\CallLike && !$node->isPartialFunctionApplication()) {
						foreach ($node->getArgs() as $arg) {
							if (isset($certainArguments[$arg->value->getStartFilePos()])) {
								$this->flows->feed($flow, $node, $scope);

								break;
							}
						}
					}

					// Every write PHPStan sees, a by-reference argument included (its virtual assignment).
					if ($node instanceof VariableAssignNode) {
						$variable = $node->getVariable();
						if (is_string($variable->name)) {
							$typedWrites[$variable->name] = true;
							$definitions->written($variable->getStartFilePos());
							if (isset($lineNames[$variable->name])) {
								$lineTypes[$variable->name][$variable->getStartLine()][] = $scope->getType(
									$node->getAssignedExpr(),
								);
							}

							if ($flow !== null && isset($certainArguments[$variable->getStartFilePos()])) {
								$this->flows->feed($flow, $node, $scope);
							}
						}

						return;
					}

					if ($node instanceof SeedStatement && $node->seed === Seed::Named) {
						$this->nameWritten($node, $scope, $definitions);

						return;
					}

					if (self::isMarker($node, Seed::Enter)) {
						$entered = true;
						// This walk's own answers of the calls, apart from another context's walk of the same parse.
						$attached = $node->getAttribute(FileFlow::Attribute);
						$flow = $attached instanceof FileFlow ? $attached->fresh() : null;

						return;
					}

					// What the file sees after the header and the include sites' variables are applied.
					if (
						$entered
						&& $base === null
						&& $node instanceof Stmt
						&& $node->getAttribute(SeedVisitor::SyntheticAttribute) !== true
					) {
						$base = ScopeVariables::of($scope, $flags);
					}

					if ($node instanceof Return_) {
						$ends[] = $this->endVariables($scope, $flags, $written);
						$returns[] = $node->expr !== null ? $scope->getType($node->expr) : new NullType();

						return;
					}

					if (self::isMarker($node, Seed::End)) {
						$base ??= ScopeVariables::of($scope, $flags);
						$ends[] = $this->endVariables($scope, $flags, $written);
						$reachesEnd = true;
					}
				},
			);
		} finally {
			if ($stored === null) {
				$store->remove($file);
			} else {
				$store->put($file, $stored);
			}
		}

		$typedCertain = $flow !== null ? $flow->promised($certainArguments) : [];
		if (!$script) {
			$reachesEnd = true;
		}

		if ($reachesEnd) {
			$returns[] = new ConstantIntegerType(1);
		}

		$exit = null;
		if ($ends !== []) {
			$exit = $this->exit($base ?? $typedEntry, $ends, $written, $mayWrite, $unset);
			// The includers see the declared type of an output, as a caller sees a @param-out type.
			foreach ($outputs as $name => [$description]) {
				$exit[$name] = [$description, true, false];
			}
		}

		$result = [
			'exit' => !$script
				? []
				: ($exit === null ? null : self::demanded(
					$exit,
					array_key_exists($file, $this->demands) ? $this->demands[$file] : [],
				)),
			'includeType' => $returns === [] ? 'never' : $this->descriptions->describe(
				TypeCombinator::union(...$returns),
			),
			'requires' => $this->requires($reads, $definitions),
			'ends' => $returns === [] ? self::sortedNames($stops) ?? [] : [],
			'touched' => self::sortedNames($touched) ?? [],
		];

		$defines = self::sortedNames(array_intersect_key(
			$facts['defines'] + $typedWrites + $definitions->ofIncludes(),
			array_filter($result['exit'] ?? []),
		)) ?? [];

		$walked = [
			'entry' => $entry,
			'included' => $included,
			'result' => $result,
			'defines' => $defines,
			'header' => $inputs,
			'optional' => array_keys($optional),
			'outputs' => $outputs,
			'invalidOutputs' => $facts['invalidOutputs'],
			'resolved' => array_map(static fn (array $targets): array => array_keys($targets), $resolved),
			'typedWrites' => self::sortedNames($typedWrites) ?? [],
			'typedCertain' => self::sortedNames($typedCertain) ?? [],
			'lineTypes' => $this->describedLines($lineTypes),
			'names' => $names,
			'digest' => sha1(serialize([$result, $defines, $mayWrite === null])),
		];

		// Only the walk knows them, and PHPStan names an included file only by a path it folds itself. Of an excluded one
		// it matters only that it is there (areFiles()).
		$targets = array_values(array_filter(
			array_keys(array_replace([], ...array_values($resolved))),
			fn (string $target): bool => !$this->universe->isExcluded($target),
		));

		return [$walked, Dependencies::merge($found, Dependencies::create($file, [], [], [], $targets))];
	}

	/**
	 * Keeps the names an expression naming the variables of a read by name has here, null for any.
	 *
	 * @param array<string, string> $expressions
	 * @param array<int, true> $settled
	 * @param array<string, list<string>|null> $names
	 */
	private function nameRead(
		Expr $node,
		Scope $scope,
		string $file,
		array $expressions,
		array $settled,
		array &$names
	): void
	{
		$key = ReadNames::key($node);
		if (!isset($expressions[$key]) || $this->siteFile->of($scope) !== $file) {
			return;
		}

		// A trait's body has the names of every class using it, which this walk does not see.
		$here = !$scope->isInTrait()
			? ReadNames::of($node, $expressions[$key], $scope, $this->onceTargets, $settled)
			: null;
		$before = array_key_exists($key, $names) ? $names[$key] : [];
		$names[$key] = $here !== null && $before !== null
			? array_values(array_unique(array_merge($before, $here)))
			: null;
	}

	private function nameWritten(SeedStatement $marker, Scope $scope, OwnDefinitions $definitions): void
	{
		/** @var list<array{Expr, Expr\CallLike|null, int, bool}> $writes */
		$writes = $marker->getAttribute(SeedVisitor::WritesAttribute);
		foreach ($writes as [$write, $call, $argument, $settled]) {
			$definitions->named(
				$write->getStartFilePos(),
				$settled ? $this->writtenNames->of($write, $call, $argument, $scope) ?? [] : [],
			);
		}
	}

	/**
	 * What a file included here defines, and what it requires and the context does not certainly define.
	 *
	 * @param TypedVariables $entry
	 * @param array<string, true> $optional
	 * @param Reads $reads
	 */
	private function readByIncluded(
		Include_ $include,
		Scope $scope,
		string $file,
		array $entry,
		array $optional,
		OwnDefinitions $definitions,
		array &$reads
	): void
	{
		assert($this->store !== null);
		$position = $include->getStartFilePos();
		$facts = $this->facts->of($file);
		$origins = $facts['includeOrigins'][$position] ?? [];
		foreach ($this->pathResolver->resolve($include->expr, $this->siteFile->of($scope), $scope) ?? [] as $target) {
			$runs = $this->runs->of($include, $target, $scope);
			if ($runs === IncludeRuns::NoOp || $runs === IncludeRuns::Unfollowed) {
				continue;
			}

			[$targetEntry, $context] = $this->contexts->derive($target, $scope);
			$result = $this->resolve($target, $targetEntry, $context);
			$walked = $this->memo[$target][$context] ?? null;
			$definitions->included(
				$position,
				$walked !== null
					? $walked['defines']
					: ScopeVariables::names(($result['exit'] ?? []) + $this->store->overwritesOf($target)),
			);
			foreach ($result !== null ? $result['requires'] : [] as $name => [$certain, $in]) {
				if (($entry[$name][1] ?? false) || isset($optional[$name])) {
					continue;
				}

				$origin = $origins[$name] ?? $origins[''] ?? null;
				$reads[] = [$name, $certain, $in, $origin !== null ? $facts['distinctOrigins'][$origin] : null, true];
			}
		}
	}

	/**
	 * The reads the includer has to define the variable for: not those only the file's own unset() leaves undefined, nor
	 * those the file may have defined the variable for and that are reported in the file.
	 *
	 * @param Reads $reads
	 * @return Requires
	 */
	private function requires(array $reads, OwnDefinitions $definitions): array
	{
		$requires = [];
		foreach ($reads as [$name, $certain, $file, $origins, $passedOn]) {
			$defines = $definitions->defines($origins, $name);
			if (
				($origins !== null && $origins['unset'])
				|| ($defines && ($passedOn || $this->isReportedInFile($name)))
			) {
				continue;
			}

			$certain = $certain && !$defines;
			$requires[$name] = isset($requires[$name])
				? [$requires[$name][0] || $certain, $requires[$name][1]]
				: [$certain, $file];
		}

		return $requires;
	}

	/**
	 * Whether PHPStan reports a top-level read of the variable where it may be undefined.
	 */
	private function isReportedInFile(string $name): bool
	{
		return $this->checkMaybeUndefinedVariables
			&& (!$this->cliArgumentsVariablesRegistered || ($name !== 'argc' && $name !== 'argv'));
	}

	/**
	 * Whether the file is analysed with its includers' contexts: a configured entry script is not, even where something
	 * includes it.
	 */
	private function isIncludeOnly(IncludeGraph $graph, string $file): bool
	{
		if (!$graph->isIncludeOnly($file)) {
			return false;
		}

		$file = FilePaths::normalized($file);
		foreach ($this->entryScripts as $pattern) {
			if ($pattern === $file || fnmatch($pattern, $file, FNM_PATHNAME)) {
				return false;
			}
		}

		return true;
	}

	private static function isMarker(Node $node, string $method): bool
	{
		return $node instanceof SeedStatement && $node->seed === $method;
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
		foreach (ScopeVariables::names($variables) as $name) {
			if (isset($demand[$name]) || OnceFlags::fileOf($name) !== null) {
				$demanded[$name] = $variables[$name];
			}
		}

		return $demanded;
	}

	/**
	 * @param list<string> $order
	 * @return array{array<string, array<string, true>|null>, array<string, array<string, true>|null>} what each file
	 *     mentions, and what flows into it, closed over its includes; what flows into a file outside the analysed paths
	 *     too, the inputs its header declares
	 */
	private function readSets(IncludeGraph $graph, array $order): array
	{
		$mentions = [];
		$reads = [];
		$assigned = [];
		foreach ($order as $file) {
			$facts = $this->facts->of($file);
			$mentions[$file] = $facts['mentions'];
			$reads[$file] = $facts['reads'] !== null && $this->reachesThis($file)
				? $facts['reads'] + ['this' => true]
				: $facts['reads'];
			$assigned[$file] = $facts['assignedBefore'];
		}

		assert($this->store !== null);
		foreach ($this->store->getForeign() as $file => $foreign) {
			if ($foreign['notFollowed'] !== null) {
				// What it overwrites is passed through the files including it, which then leave it overwritten.
				$reads[$file] = array_fill_keys(array_keys($foreign['header'] + $foreign['overwrites']), true);
			}
		}

		return [$mentions, self::closeOverIncludes($graph, $order, $reads, $assigned)];
	}

	/**
	 * Whether the file names $this of a method including it.
	 */
	private function reachesThis(string $file): bool
	{
		$facts = $this->facts->of($file);

		return $facts['this']
			|| $facts['reachesAny']
			|| ($facts['header'] !== null && isset($this->headerTypes->declared($facts['header'])['this']));
	}

	/**
	 * What a file includes at its top level reads the file's variables too, but for those the file assigned on every
	 * path before the include.
	 *
	 * @param list<string> $order
	 * @param array<string, array<string, true>|null> $reads
	 * @param array<string, array<int, array<string, true>>> $assigned by file and include position, the names what the
	 *     include reads does not count for: those assigned on every path before it
	 * @return array<string, array<string, true>|null>
	 */
	private static function closeOverIncludes(
		IncludeGraph $graph,
		array $order,
		array $reads,
		array $assigned = []
	): array
	{
		$includees = array_reverse($order);
		$closed = [];
		$cyclic = false;
		do {
			$changed = false;
			foreach ($includees as $file) {
				$closed[$file] = true;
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

					$before = $assigned[$file][$site->position] ?? [];
					foreach ($site->targets as $target) {
						if (!array_key_exists($target, $reads)) {
							continue;
						}

						$cyclic = $cyclic || !isset($closed[$target]);
						if ($reads[$target] === null) {
							$reads[$file] = null;
							$changed = true;

							continue 3;
						}

						$merged = $reads[$file] + ($before !== []
							? array_diff_key($reads[$target], $before)
							: $reads[$target]);
						if (count($merged) !== count($reads[$file])) {
							$reads[$file] = $merged;
							$changed = true;
						}
					}
				}
			}
		} while ($changed && $cyclic);

		return $reads;
	}

	/**
	 * @param list<string> $flags
	 * @param array<string, true> $written
	 * @return TypedVariables
	 */
	private function endVariables(Scope $scope, array $flags, array $written): array
	{
		$variables = ScopeVariables::of($scope, $flags);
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
	 * @param array<string, true>|null $mayWrite
	 * @param array<string, true> $unset
	 * @return Exit
	 */
	private function exit(array $entry, array $ends, array $written, ?array $mayWrite, array $unset): array
	{
		$atEnd = $this->merge($this->asSites($ends));
		$names = $written;
		foreach (ScopeVariables::names($atEnd) as $name) {
			[$type, $certain] = $atEnd[$name];
			if ($mayWrite !== null && !isset($mayWrite[$name]) && OnceFlags::fileOf($name) === null) {
				// PHPStan's scope holds a variable the file only tests (isset(), empty(), ??); PHP creates nothing.
				if (!isset($entry[$name])) {
					continue;
				}

				// Unwritten, the variable keeps what it held: the paths that go on may narrow its type, testing it changes
				// neither its type nor whether it is defined.
				[$entryType, $certain] = $entry[$name];
				$type = $entryType->isSuperTypeOf($type)->yes() ? $type : $entryType;
				$atEnd[$name] = [$type, $certain];
			}

			if (
				!isset($entry[$name])
				|| $entry[$name][1] !== $certain
				|| (
					!$entry[$name][0]->equals($type)
					&& $this->descriptions->describe($entry[$name][0]) !== $this->descriptions->describe($type)
				)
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

}
