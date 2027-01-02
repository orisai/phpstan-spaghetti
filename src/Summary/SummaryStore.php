<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Summary;

use OriPhpstan\Spaghetti\Includes\ConstantTable;
use OriPhpstan\Spaghetti\Includes\IncludeReach;
use OriPhpstan\Spaghetti\Includes\OutsideFiles;
use OriPhpstan\Spaghetti\Includes\SourceFacts;
use OriPhpstan\Spaghetti\Includes\StoreFile;
use OriPhpstan\Spaghetti\Seam\AnalysisRuntime;
use OriPhpstan\Spaghetti\Seam\BuildWorkers;
use OriPhpstan\Spaghetti\Seam\EditedFile;
use OriPhpstan\Spaghetti\Seam\MainRun;
use OriPhpstan\Spaghetti\Seam\WalkDependencies;
use OriPhpstan\Spaghetti\Typing\IncludeEnds;
use PHPStan\DependencyInjection\Container;
use RuntimeException;
use Throwable;
use function array_fill_keys;
use function array_key_exists;
use function array_keys;
use function array_slice;
use function arsort;
use function assert;
use function count;
use function file_get_contents;
use function file_put_contents;
use function filemtime;
use function getmypid;
use function glob;
use function implode;
use function is_array;
use function is_dir;
use function is_file;
use function mkdir;
use function rename;
use function serialize;
use function sha1;
use function sprintf;
use function substr;
use function unlink;
use function unserialize;

/**
 * @phpstan-type Foreign array{notFollowed: NotFollowed|null, through: array{NotFollowed|null, string}|null, header: Declared, optional: list<string>, outputs: Declared, overwrites: array<string, Overwrite>, clobbered: array<string, true>}
 * @phpstan-type Overwrite array{bool, bool, bool}
 * @phpstan-type Clobber array{byName: bool, written: bool}
 * @phpstan-import-type NotFollowed from OutsideFiles
 * @phpstan-import-type Signature from HeaderTypes
 * @phpstan-import-type Shape from FileSummary
 * @phpstan-import-type Variables from FileSummary
 * @phpstan-import-type Result from FileSummary
 * @phpstan-import-type Recorded from WalkDependencies
 * @phpstan-import-type Declared from FileSummary
 */
final class SummaryStore
{

	private const KeptConfigurations = 4;

	private const Summaries = 'summaries';

	private const Build = 'build';

	private const Dependencies = 'dependencies';

	/** The key of the flags of the files that include nothing. */
	private const NoFile = '';

	private Container $container;

	private FileUniverse $universe;

	private AnalysisRuntime $runtime;

	private ConstantTable $constants;

	private string $cacheDirectory;

	/** @var array<string, FileSummary>|null */
	private ?array $summaries = null;

	/** @var StoreFile|null what was persisted, where the summaries not asked for yet are */
	private ?StoreFile $store = null;

	private bool $building = false;

	private ?string $resumed = null;

	/** @var array<string, true> */
	private array $noOpSites = [];

	/** @var array<string, list<string>> */
	private array $cycleSites = [];

	/** @var list<string> */
	private array $onceTargets = [];

	/** @var list<list<string>> */
	private array $flagSets = [];

	/** @var array<string, int> by file the index of its flags in $flagSets */
	private array $flags = [];

	/** @var array<string, true> */
	private array $unfollowedSites = [];

	private ?IncludeReach $includeReach = null;

	/** @var array<string, Foreign> */
	private array $foreign = [];

	/** @var array<string, Signature> */
	private array $signatures = [];

	/** @var array<string, array<string, Clobber>> by analysed file */
	private array $clobbered = [];

	/** @var array<string, true> */
	private array $internal = [];

	/** @var (callable(string, Variables, string): (Result|null))|null */
	private $resolver = null;

	/** @var array<string, array<string, true>|null> */
	private array $reads = [];

	private SummarySalt $summarySalt;

	private SourceFacts $facts;

	private ?string $salt = null;

	private string $walkDirectory;

	private int $builds = 0;

	private WalkDependencies $walkDependencies;

	private MainRun $mainRun;

	/** @var Recorded */
	private array $dependencies = ['files' => [], 'packages' => [], 'absent' => []];

	private EditedFile $editedFile;

	public function __construct(
		Container $container,
		FileUniverse $universe,
		AnalysisRuntime $runtime,
		SummarySalt $summarySalt,
		SourceFacts $facts,
		ConstantTable $constants,
		WalkDependencies $walkDependencies,
		MainRun $mainRun,
		string $cacheDirectory,
		EditedFile $editedFile
	)
	{
		$this->editedFile = $editedFile;
		$this->mainRun = $mainRun;
		$this->walkDependencies = $walkDependencies;
		$this->summarySalt = $summarySalt;
		$this->facts = $facts;
		$this->walkDirectory = $cacheDirectory . '/orisai-spaghetti/walks';
		$this->constants = $constants;
		$this->container = $container;
		$this->universe = $universe;
		$this->runtime = $runtime;
		$this->cacheDirectory = $cacheDirectory . '/orisai-spaghetti' . ($editedFile->isChanged() ? '/editor' : '');
	}

	public function get(string $file): ?FileSummary
	{
		if ($this->summaries === null && !$this->building) {
			$this->load();
		}

		if (!isset($this->summaries[$file]) && $this->store !== null) {
			/** @var array<string, Shape|null> $shapes */
			$shapes = [$file => $this->store->get(self::Summaries, $file)];
			if ($shapes[$file] !== null) {
				$this->summaries[$file] = FileSummary::fromArray($shapes[$file]);
			}
		}

		return $this->summaries[$file] ?? null;
	}

	/**
	 * @param (callable(string, Variables, string): (Result|null))|null $resolver
	 * @param array<string, array<string, true>|null> $reads
	 */
	public function useResolver(?callable $resolver, array $reads): void
	{
		$this->resolver = $resolver;
		$this->reads = $reads;
	}

	public function isBuilding(): bool
	{
		return $this->resolver !== null;
	}

	/**
	 * @param Variables $entry
	 * @return Result|null
	 */
	public function resolveContext(string $target, array $entry, string $context): ?array
	{
		return $this->resolver !== null ? ($this->resolver)($target, $entry, $context) : null;
	}

	/**
	 * @return array<string, true>|null
	 */
	public function readsOf(string $file): ?array
	{
		if ($this->resolver !== null) {
			return array_key_exists($file, $this->reads) ? $this->reads[$file] : [];
		}

		$summary = $this->get($file);
		if ($summary === null) {
			return [];
		}

		return $summary->reads === null ? null : array_fill_keys($summary->reads, true);
	}

	public function ensureBuilt(): void
	{
		if ($this->summaries === null && !$this->building) {
			$this->load();
		}
	}

	/**
	 * @param list<string> $files
	 */
	public function build(array $files): void
	{
		$this->builds++;
		$this->building = true;
		$this->summaries = [];
		$this->store = null;
		$this->putGraph([], [], [], []);
		$this->putFlags([]);
		$this->includeReach = null;
		$this->foreign = [];
		$this->signatures = [];
		$this->clobbered = [];
		$this->internal = [];
		try {
			// The main process walks the scripts before PHPStan loads its runtime stubs for PHP < 8 and the bootstrap files.
			$this->runtime->prepare();
			$builder = $this->container->getByType(SummaryBuilder::class);
			$this->salt();
			$this->facts->prefetch($files, $this->container->getByType(BuildWorkers::class));
			$salt = $this->summarySalt->walks();
			$cache = new WalkCache($this->walkDirectory, $salt);
			$builder->build($files, $this, $cache, $salt);
			$cache->finish();
			$this->facts->persist();
		} finally {
			$this->building = false;
		}
	}

	/**
	 * In a spawned worker of the build: the build as the main process had it when it wrote the state (SummaryBuilder).
	 */
	public function resume(string $state): void
	{
		if ($this->resumed === $state) {
			return;
		}

		$data = @unserialize((string) @file_get_contents($state), ['allowed_classes' => false]);
		if (!is_array($data)) {
			throw new RuntimeException(sprintf('orisai/phpstan-spaghetti: no build state in %s.', $state));
		}

		$this->building = true;
		$this->summaries = [];
		$this->facts->useSalt($this->summarySalt->parse());
		$this->runtime->prepare();
		$this->container->getByType(SummaryBuilder::class)->resume($data, $this, $this->walkDirectory);
		$this->resumed = $state;
	}

	/**
	 * @param Recorded $dependencies
	 */
	public function putDependencies(array $dependencies): void
	{
		$this->dependencies = $dependencies;
	}

	public function getBuildCount(): int
	{
		return $this->builds;
	}

	public function remove(string $file): void
	{
		unset($this->summaries[$file]);
	}

	public function put(string $file, FileSummary $summary): void
	{
		$this->summaries[$file] = $summary;
	}

	/**
	 * @param array<string, true> $noOpSites
	 * @param array<string, list<string>> $cycleSites
	 * @param list<string> $onceTargets
	 * @param array<string, true> $unfollowedSites
	 */
	public function putGraph(array $noOpSites, array $cycleSites, array $onceTargets, array $unfollowedSites): void
	{
		$this->noOpSites = $noOpSites;
		$this->unfollowedSites = $unfollowedSites;
		$this->cycleSites = $cycleSites;
		$this->onceTargets = $onceTargets;
	}

	/**
	 * @param array<string, Signature> $signatures
	 */
	public function putSignatures(array $signatures): void
	{
		$this->signatures = $signatures;
	}

	/**
	 * @param array<string, array<string, Clobber>> $clobbered
	 */
	public function putClobbered(array $clobbered): void
	{
		$this->clobbered = $clobbered;
	}

	/**
	 * The variables an analysed file others may include says it uses for itself.
	 *
	 * @return array<string, Clobber> whether the file writes variables by name, whether it may write this one
	 */
	public function clobberedBy(string $file): array
	{
		$this->ensureBuilt();

		return $this->clobbered[$file] ?? [];
	}

	/**
	 * @param array<string, true> $internal
	 */
	public function putInternal(array $internal): void
	{
		$this->internal = $internal;
	}

	/**
	 * Whether the included file, analysed or not, is marked `@internal`.
	 */
	public function isInternal(string $file): bool
	{
		$this->ensureBuilt();

		return isset($this->internal[$file]);
	}

	/**
	 * What the header of an included file, analysed or not, says it throws and returns.
	 *
	 * @return Signature|null
	 */
	public function signatureOf(string $file): ?array
	{
		$this->ensureBuilt();

		return $this->signatures[$file] ?? null;
	}

	/**
	 * What an include of the file gives with the value its header declares.
	 *
	 * @param Result|null $result what its code gives, null where that is not known
	 * @return Result|null
	 */
	public function declaredResult(string $file, ?array $result): ?array
	{
		$signature = $this->signatureOf($file);
		$returns = $signature['returns'][0] ?? 'void';
		if ($signature === null || $returns === 'void') {
			return $result;
		}

		$result ??= ['exit' => [], 'includeType' => 'mixed', 'requires' => [], 'ends' => [], 'touched' => []];
		if ($returns === 'never') {
			$result['exit'] = null;
			if ($result['includeType'] !== 'never') {
				$result['ends'] = [IncludeEnds::Exit, Throwable::class];
			}
		}

		$result['includeType'] = $returns;

		return $result;
	}

	/**
	 * @param array<string, Foreign> $foreign
	 */
	public function putForeign(array $foreign): void
	{
		$this->foreign = $foreign;
	}

	/**
	 * The files outside the analysed paths that analysed files, or followed ones of these, include.
	 *
	 * @return array<string, Foreign>
	 */
	public function getForeign(): array
	{
		$this->ensureBuilt();

		return $this->foreign;
	}

	/**
	 * @return Foreign|null
	 */
	public function foreign(string $file): ?array
	{
		$this->ensureBuilt();

		return $this->foreign[$file] ?? null;
	}

	/**
	 * What an include of a file outside the analysed paths gives: the outputs its header declares, nothing without.
	 *
	 * @return Result|null
	 */
	public function foreignResult(string $file): ?array
	{
		$this->ensureBuilt();
		$foreign = $this->foreign[$file] ?? null;
		if ($foreign === null || $foreign['outputs'] === []) {
			return null;
		}

		$exit = [];
		foreach ($foreign['outputs'] as $name => [$description]) {
			$exit[$name] = [$description, true, false];
		}

		return ['exit' => $exit, 'includeType' => 'mixed', 'requires' => [], 'ends' => [], 'touched' => []];
	}

	/**
	 * What a file writes though its type is not known: the code of one outside the analysed paths described by its header
	 * without declaring it, an analysed one by name where its header says so.
	 *
	 * @return array<string, Overwrite> whether on every path back to the includer, whether it may assign it, whether it may
	 *     unset it
	 */
	public function overwritesOf(string $file): array
	{
		$overwrites = $this->foreign($file)['overwrites'] ?? [];
		foreach ($this->clobberedBy($file) as $name => $clobber) {
			if ($clobber['byName']) {
				$overwrites[$name] = [true, true, true];
			}
		}

		return $overwrites;
	}

	/**
	 * The header (inputs, outputs, the optional inputs' names and the clobbered variables) of an included file, analysed
	 * or not.
	 *
	 * @return array{Declared, Declared, list<string>, array<string, true>}|null
	 */
	public function contractOf(string $file): ?array
	{
		$summary = $this->get($file);
		if ($summary !== null) {
			$header = [];
			foreach ($summary->header as $name => [$description, $line]) {
				$header[$name] = [$description, $line];
			}

			return [$header, $summary->outputs, $summary->optional, array_fill_keys(
				array_keys($this->clobberedBy($file)),
				true,
			)];
		}

		$foreign = $this->foreign($file);

		return $foreign !== null
			? [$foreign['header'], $foreign['outputs'], $foreign['optional'], $foreign['clobbered']]
			: null;
	}

	public function putIncludeReach(IncludeReach $includeReach): void
	{
		$this->includeReach = $includeReach;
	}

	public function getIncludeReach(): IncludeReach
	{
		$this->ensureBuilt();
		assert($this->includeReach !== null);

		return $this->includeReach;
	}

	/**
	 * @return list<string>
	 */
	public function getOnceTargets(): array
	{
		$this->ensureBuilt();

		return $this->onceTargets;
	}

	/**
	 * @param array<string, array<string, true>|null> $reach the `_once` targets each file may include (IncludeGraph::reachOf())
	 */
	public function putFlags(array $reach): void
	{
		$indexes = [];
		$this->flagSets = [];
		$this->flags = [];
		foreach ([self::NoFile => []] + $reach as $file => $targets) {
			$flags = [];
			foreach ($this->onceTargets as $flag) {
				if ($targets === null || isset($targets[$flag]) || $flag[0] === "\0") {
					$flags[] = $flag;
				}
			}

			$key = implode("\n", $flags);
			if (!isset($indexes[$key])) {
				$indexes[$key] = count($this->flagSets);
				$this->flagSets[] = $flags;
			}

			$this->flags[$file] = $indexes[$key];
		}
	}

	/**
	 * The flags the scopes of a file keep: of the `_once` targets that it, or what it includes at any depth, may include,
	 * as no other is read or set there, and those that are of no file.
	 *
	 * @return list<string>
	 */
	public function flagsOf(string $file): array
	{
		$this->ensureBuilt();

		return $this->flagSets[$this->flags[$file] ?? $this->flags[self::NoFile]];
	}

	public function isNoOpSite(string $key): bool
	{
		$this->ensureBuilt();

		return isset($this->noOpSites[$key]);
	}

	public function isUnfollowedSite(string $key): bool
	{
		$this->ensureBuilt();

		return isset($this->unfollowedSites[$key]);
	}

	/**
	 * @return list<string>|null
	 */
	public function getCycle(string $key): ?array
	{
		$this->ensureBuilt();

		return $this->cycleSites[$key] ?? null;
	}

	public function graphDigest(): string
	{
		$this->ensureBuilt();

		return sha1(serialize([
			$this->noOpSites,
			$this->cycleSites,
			$this->onceTargets,
			$this->unfollowedSites,
			$this->constants->all(),
		]));
	}

	/**
	 * @return array<string, FileSummary>
	 */
	public function all(): array
	{
		foreach ($this->store !== null ? $this->store->getKeys(self::Summaries) : [] as $file) {
			$this->get($file);
		}

		return $this->summaries ?? [];
	}

	private function load(): void
	{
		// PHPStan's worker reads what its main process checked or built, neither hashing nor reading more than it needs.
		$checked = $this->mainRun->ofMain();
		$store = $checked !== null ? StoreFile::ofPath($checked['path']) : null;
		if ($checked !== null && $store !== null && ($store->getHead()['identity'] ?? null) === $checked['identity']) {
			$this->runtime->prepare();
			$this->open($store);

			return;
		}

		$files = $this->universe->getFiles();
		$digest = $this->digest($files);
		$cacheFile = $this->getCacheFile();
		$contents = is_file($cacheFile) ? @file_get_contents($cacheFile) : false;
		$store = $contents !== false ? StoreFile::ofContents($contents) : null;
		$identity = $this->salt() . $digest;
		if (
			$store !== null
			&& ($store->getHead()['identity'] ?? null) === $identity
			&& $this->walkDependencies->unchanged($store->get(self::Build, self::Dependencies))
		) {
			$this->open($store);
			$this->facts->persist();
		} else {
			$this->build($files);
			$this->persist($identity);
		}

		$this->mainRun->publish(['path' => $cacheFile, 'identity' => $identity]);
	}

	private function open(StoreFile $store): void
	{
		$this->store = $store;
		$this->summaries = [];
		/**
		 * @var array{
		 *     noOpSites: array<string, true>,
		 *     cycleSites: array<string, list<string>>,
		 *     onceTargets: list<string>,
		 *     flagSets: list<list<string>>,
		 *     flags: array<string, int>,
		 *     unfollowedSites: array<string, true>,
		 *     foreign: array<string, Foreign>,
		 *     signatures: array<string, Signature>,
		 *     clobbered: array<string, array<string, Clobber>>,
		 *     internal: array<string, true>,
		 *     constants: array<string, list<string>|null>,
		 * } $head
		 */
		$head = $store->getHead();
		$this->flagSets = $head['flagSets'];
		$this->flags = $head['flags'];
		$this->putGraph($head['noOpSites'], $head['cycleSites'], $head['onceTargets'], $head['unfollowedSites']);
		$this->includeReach = IncludeReach::ofStore($store);
		$this->foreign = $head['foreign'];
		$this->signatures = $head['signatures'];
		$this->clobbered = $head['clobbered'];
		$this->internal = $head['internal'];
		$this->constants->replace($head['constants']);
	}

	private function persist(string $identity): void
	{
		$summaries = [];
		foreach ($this->all() as $file => $summary) {
			$summaries[$file] = serialize($summary->toArray());
		}

		$contents = StoreFile::pack([
			'identity' => $identity,
			'noOpSites' => $this->noOpSites,
			'cycleSites' => $this->cycleSites,
			'onceTargets' => $this->onceTargets,
			'flagSets' => $this->flagSets,
			'flags' => $this->flags,
			'unfollowedSites' => $this->unfollowedSites,
			'foreign' => $this->foreign,
			'signatures' => $this->signatures,
			'clobbered' => $this->clobbered,
			'internal' => $this->internal,
			'constants' => $this->constants->all(),
		], [
			self::Build => [self::Dependencies => serialize($this->dependencies)],
			self::Summaries => $summaries,
		] + $this->getIncludeReach()->pack());
		$this->dependencies = ['files' => [], 'packages' => [], 'absent' => []];
		$store = StoreFile::ofContents($contents);
		assert($store !== null);
		$this->open($store);
		if (!is_dir($this->cacheDirectory)) {
			@mkdir($this->cacheDirectory, 0777, true); // @codeCoverageIgnore IO: the directory removed during the run
		}

		$cacheFile = $this->getCacheFile();
		$temporary = $cacheFile . '.' . getmypid();
		if (@file_put_contents($temporary, $contents) === false || !@rename($temporary, $cacheFile)) {
			@unlink($temporary); // @codeCoverageIgnore IO: writing or renaming the summary cache failed
		}

		// The temporaries of the processes killed writing one.
		$leftovers = glob($this->cacheDirectory . '/summaries-*.ser.*');
		foreach ($leftovers !== false ? $leftovers : [] as $leftover) {
			@unlink($leftover);
		}

		// The summaries of a few configurations are kept, so that switching back to one (a profiler extension loaded
		// or not, another PHP version) finds them.
		$others = [];
		$paths = glob($this->cacheDirectory . '/summaries-*.ser');
		foreach ($paths !== false ? $paths : [] as $path) {
			if ($path !== $cacheFile) {
				$others[$path] = (int) @filemtime($path);
			}
		}

		arsort($others);
		foreach (array_slice(array_keys($others), self::KeptConfigurations - 1) as $path) {
			@unlink($path);
		}
	}

	public function getCacheFile(): string
	{
		return $this->cacheDirectory . '/summaries-' . substr($this->salt(), 0, 16) . '.ser';
	}

	/**
	 * @param list<string> $files
	 */
	private function digest(array $files): string
	{
		$hashes = [];
		foreach ($files as $file) {
			$hashes[$file] = $this->editedFile->identityOf($file);
		}

		return sha1(serialize([$hashes, $this->salt()]));
	}

	private function salt(): string
	{
		if ($this->salt !== null) {
			return $this->salt;
		}

		$this->facts->useSalt($this->summarySalt->parse());
		$files = $this->universe->getFiles();
		$this->runtime->prepare();
		$names = $this->facts->namesOf($files, $this->container->getByType(BuildWorkers::class));

		return $this->salt = $this->summarySalt->summaries($names);
	}

}
