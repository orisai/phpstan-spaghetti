<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Summary;

use OriPhpstan\Spaghetti\Includes\ConstantTable;
use OriPhpstan\Spaghetti\Includes\SourceFacts;
use OriPhpstan\Spaghetti\Seam\AnalysisRuntime;
use PHPStan\DependencyInjection\Container;
use function array_keys;
use function array_slice;
use function arsort;
use function file_get_contents;
use function file_put_contents;
use function filemtime;
use function getmypid;
use function glob;
use function in_array;
use function is_array;
use function is_dir;
use function is_file;
use function mkdir;
use function rename;
use function serialize;
use function sha1;
use function sha1_file;
use function sort;
use function substr;
use function unlink;
use function unserialize;

/**
 * @phpstan-import-type Shape from FileSummary
 */
final class SummaryStore
{

	private const KeptConfigurations = 4;

	private Container $container;

	private FileUniverse $universe;

	private AnalysisRuntime $runtime;

	private ConstantTable $constants;

	private string $cacheDirectory;

	/** @var array<string, FileSummary>|null */
	private ?array $summaries = null;

	private bool $building = false;

	/** @var array<string, true> */
	private array $noOpSites = [];

	/** @var array<string, list<string>> */
	private array $cycleSites = [];

	/** @var list<string> */
	private array $onceTargets = [];

	/** @var list<string> */
	private array $unsettled = [];

	/** @var array<string, true>|null */
	private ?array $reading = null;

	private SummarySalt $summarySalt;

	private SourceFacts $facts;

	private ?string $salt = null;

	private string $walkDirectory;

	public function __construct(
		Container $container,
		FileUniverse $universe,
		AnalysisRuntime $runtime,
		SummarySalt $summarySalt,
		SourceFacts $facts,
		ConstantTable $constants,
		string $cacheDirectory
	)
	{
		$this->summarySalt = $summarySalt;
		$this->facts = $facts;
		$this->walkDirectory = $cacheDirectory . '/orisai-spaghetti/walks';
		$this->constants = $constants;
		$this->container = $container;
		$this->universe = $universe;
		$this->runtime = $runtime;
		$this->cacheDirectory = $cacheDirectory . '/orisai-spaghetti';
	}

	public function get(string $file): ?FileSummary
	{
		if ($this->summaries === null && !$this->building) {
			$this->load();
		}

		if ($this->reading !== null) {
			$this->reading[$file] = true;
		}

		return $this->summaries[$file] ?? null;
	}

	public function startReading(): void
	{
		$this->reading = [];
	}

	/**
	 * @return list<string>
	 */
	public function stopReading(): array
	{
		$files = array_keys($this->reading ?? []);
		sort($files);
		$this->reading = null;

		return $files;
	}

	/**
	 * @param list<string> $files
	 */
	public function putUnsettled(array $files): void
	{
		$this->unsettled = $files;
	}

	public function isUnsettled(string $file): bool
	{
		$this->ensureBuilt();

		return in_array($file, $this->unsettled, true);
	}

	public function ensureBuilt(): void
	{
		if ($this->summaries === null && !$this->building) {
			$this->load();
		}
	}

	/**
	 * @param list<string> $files
	 * @param array<string, FileSummary> $seed
	 */
	public function build(array $files, array $seed = []): void
	{
		$this->building = true;
		$this->summaries = [];
		$this->putGraph([], [], []);
		$this->unsettled = [];
		try {
			// The main process walks the scripts before PHPStan loads its runtime stubs for PHP < 8 and the bootstrap files.
			$this->runtime->prepare();
			$builder = $this->container->getByType(SummaryBuilder::class);
			$cache = new WalkCache($this->walkDirectory);
			$builder->build($files, $this, $cache, $this->salt(), $seed);
			$cache->flush();
			$this->facts->persist();
		} finally {
			$this->building = false;
		}
	}

	public function remove(string $file): void
	{
		unset($this->summaries[$file]);
	}

	/**
	 * @param array<string, FileSummary> $summaries
	 */
	public function replace(array $summaries): void
	{
		$this->summaries = $summaries;
	}

	public function put(string $file, FileSummary $summary): void
	{
		$this->summaries[$file] = $summary;
	}

	/**
	 * @param array<string, true> $noOpSites
	 * @param array<string, list<string>> $cycleSites
	 * @param list<string> $onceTargets
	 */
	public function putGraph(array $noOpSites, array $cycleSites, array $onceTargets): void
	{
		$this->noOpSites = $noOpSites;
		$this->cycleSites = $cycleSites;
		$this->onceTargets = $onceTargets;
	}

	/**
	 * @return list<string>
	 */
	public function getOnceTargets(): array
	{
		$this->ensureBuilt();

		return $this->onceTargets;
	}

	public function isNoOpSite(string $key): bool
	{
		$this->ensureBuilt();

		return isset($this->noOpSites[$key]);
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
			$this->unsettled,
			$this->constants->all(),
		]));
	}

	/**
	 * @return array<string, FileSummary>
	 */
	public function all(): array
	{
		return $this->summaries ?? [];
	}

	private function load(): void
	{
		$files = $this->universe->getFiles();
		$digest = $this->digest($files);
		$cacheFile = $this->cacheFile();
		$contents = is_file($cacheFile) ? @file_get_contents($cacheFile) : false;
		$seed = [];
		if ($contents !== false) {
			$data = @unserialize($contents, ['allowed_classes' => false]);
			$summaries = [];
			if (is_array($data) && ($data['salt'] ?? null) === $this->salt()) {
				/** @var array<string, Shape> $shapes */
				$shapes = $data['summaries'];
				foreach ($shapes as $file => $shape) {
					$summaries[$file] = FileSummary::fromArray($shape);
				}

				$seed = $summaries;
			}

			if (is_array($data) && ($data['digest'] ?? null) === $digest && $seed !== []) {
				$this->summaries = $summaries;
				/** @var array<string, true> $noOpSites */
				$noOpSites = $data['noOpSites'] ?? [];
				/** @var array<string, list<string>> $cycleSites */
				$cycleSites = $data['cycleSites'] ?? [];
				/** @var list<string> $onceTargets */
				$onceTargets = $data['onceTargets'] ?? [];
				$this->putGraph($noOpSites, $cycleSites, $onceTargets);
				/** @var list<string> $unsettled */
				$unsettled = $data['unsettled'] ?? [];
				$this->unsettled = $unsettled;
				/** @var array<string, list<string>|null> $constants */
				$constants = $data['constants'] ?? [];
				$this->constants->replace($constants);
				$this->facts->persist();

				return;
			}
		}

		$this->build($files, $seed);
		$this->persist($digest);
	}

	private function persist(string $digest): void
	{
		$shapes = [];
		foreach ($this->all() as $file => $summary) {
			$shapes[$file] = $summary->toArray();
		}

		if (!is_dir($this->cacheDirectory)) {
			@mkdir($this->cacheDirectory, 0777, true);
		}

		$cacheFile = $this->cacheFile();
		$temporary = $cacheFile . '.' . getmypid();
		if (@file_put_contents($temporary, serialize([
			'digest' => $digest,
			'salt' => $this->salt(),
			'summaries' => $shapes,
			'noOpSites' => $this->noOpSites,
			'cycleSites' => $this->cycleSites,
			'onceTargets' => $this->onceTargets,
			'unsettled' => $this->unsettled,
			'constants' => $this->constants->all(),
		])) !== false) {
			@rename($temporary, $cacheFile);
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

	private function cacheFile(): string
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
			$hashes[$file] = (string) sha1_file($file);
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
		$this->facts->prefetch($files, $this->container->getByType(WalkRunner::class));
		$names = [];
		foreach ($files as $file) {
			foreach ($this->facts->of($file)['names'] as $name) {
				$names[$name] = true;
			}
		}

		return $this->salt = $this->summarySalt->summaries(array_keys($names));
	}

}
