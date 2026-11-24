<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Summary;

use OriPhpstan\Spaghetti\Includes\ConstantTable;
use OriPhpstan\Spaghetti\Seam\AnalysisRuntime;
use OriPhpstan\Spaghetti\Seam\ConfigSalt;
use PHPStan\DependencyInjection\Container;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use function array_keys;
use function dirname;
use function file_get_contents;
use function file_put_contents;
use function getmypid;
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
use function unserialize;

/**
 * @phpstan-import-type Shape from FileSummary
 */
final class SummaryStore
{

	private Container $container;

	private FileUniverse $universe;

	private AnalysisRuntime $runtime;

	private ConstantTable $constants;

	private string $cacheFile;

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

	private ConfigSalt $configSalt;

	private ?string $salt = null;

	private string $walkDirectory;

	public function __construct(
		Container $container,
		FileUniverse $universe,
		AnalysisRuntime $runtime,
		ConfigSalt $configSalt,
		ConstantTable $constants,
		string $cacheDirectory
	)
	{
		$this->configSalt = $configSalt;
		$this->walkDirectory = $cacheDirectory . '/orisai-spaghetti/walks';
		$this->constants = $constants;
		$this->container = $container;
		$this->universe = $universe;
		$this->runtime = $runtime;
		$this->cacheFile = $cacheDirectory . '/orisai-spaghetti/summaries.ser';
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
		$contents = is_file($this->cacheFile) ? @file_get_contents($this->cacheFile) : false;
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

		$directory = dirname($this->cacheFile);
		if (!is_dir($directory)) {
			@mkdir($directory, 0777, true);
		}

		$temporary = $this->cacheFile . '.' . getmypid();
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
			@rename($temporary, $this->cacheFile);
		}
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

		$code = [];
		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator(dirname(__DIR__), RecursiveDirectoryIterator::SKIP_DOTS),
		);
		foreach ($iterator as $codeFile) {
			if ($codeFile instanceof SplFileInfo) {
				$code[] = $codeFile->getPathname() . ':' . sha1_file($codeFile->getPathname());
			}
		}

		sort($code);

		return $this->salt = sha1(serialize([$this->configSalt->get(), $code]));
	}

}
