<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Integration;

use OriPhpstan\Spaghetti\Seam\BuildJob;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\OriPhpstan\Spaghetti\Extension;
use Tests\OriPhpstan\Spaghetti\Toolkit\TempDirectory;
use function array_count_values;
use function array_keys;
use function basename;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function function_exists;
use function getenv;
use function glob;
use function is_array;
use function is_dir;
use function is_resource;
use function is_string;
use function json_decode;
use function json_encode;
use function ksort;
use function mkdir;
use function print_r;
use function proc_close;
use function proc_open;
use function realpath;
use function rmdir;
use function sort;
use function stream_get_contents;
use function strpos;
use function substr;
use function unlink;
use function unserialize;
use const PHP_BINARY;

// The summary build runs its facts and walks in workers: forked where PHP can fork, spawned (SpawnedRunner) where it
// cannot, whether the configuration or the command line names the analysed paths. Each file's job runs once, in a
// worker, and the findings and summaries are those of the main process alone; a warm run and a project too small to be
// worth a spawned worker spawn nothing.
final class BuildSpawnTest extends TestCase
{

	private const Root = __DIR__ . '/../..';

	private const Pages = 8;

	private const Parts = 6;

	private string $directory;

	protected function setUp(): void
	{
		$this->directory = TempDirectory::inProject('spawn');
		@mkdir($this->directory, 0777, true);
		$this->directory = (string) realpath($this->directory);
		SyntheticTree::generate($this->directory . '/tree', self::Pages, self::Parts);
	}

	protected function tearDown(): void
	{
		if (!is_dir($this->directory)) {
			return;
		}

		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator($this->directory, RecursiveDirectoryIterator::SKIP_DOTS),
			RecursiveIteratorIterator::CHILD_FIRST,
		);
		foreach ($iterator as $file) {
			if ($file instanceof SplFileInfo) {
				$file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
			}
		}

		rmdir($this->directory);
	}

	/**
	 * @return iterable<string, array{bool}>
	 */
	public static function provideModes(): iterable
	{
		yield 'forked' => [false];
		yield 'spawned' => [true];
	}

	/**
	 * @dataProvider provideModes
	 */
	public function testEachJobRunsOnceInAWorker(bool $spawned): void
	{
		if (!$spawned && !function_exists('pcntl_fork')) {
			self::markTestSkipped('Forking needs the pcntl extension.');
		}

		$alone = $this->analyse('alone', ['workers' => 1]);
		$log = $this->directory . '/workers.log';
		$first = $this->analyse('workers', ['log' => $log, 'spawned' => $spawned]);
		$jobs = LoggedBuildJob::read($log);
		$dump = $first['errorOutput'] . print_r($jobs, true);

		$byKind = [];
		foreach ($jobs as [$origin, $kind, $file]) {
			self::assertSame($spawned ? LoggedBuildJob::Spawned : LoggedBuildJob::Forked, $origin, $dump);
			$byKind[$kind][] = $file;
		}

		self::assertSame(self::universe(), self::sorted($byKind[BuildJob::Facts] ?? []), $dump);
		$walks = array_count_values($byKind[BuildJob::Walk] ?? []);
		for ($page = 0; $page < self::Pages; $page++) {
			self::assertSame(1, $walks['page_' . $page . '.php'] ?? 0, $dump);
		}

		self::assertSame([1], array_keys(array_count_values($walks)), $dump);
		self::assertSame($alone['findings'], $first['findings'], $dump);
		self::assertSame($alone['summaries'], $first['summaries'], $dump);
		self::assertSame([], glob($this->directory . '/workers/tmp/orisai-spaghetti/workers/*'), $dump);

		unlink($log);
		$warm = $this->analyse('workers', ['log' => $log, 'spawned' => $spawned]);
		self::assertSame([], LoggedBuildJob::read($log), $warm['errorOutput']);
		self::assertSame($alone['findings'], $warm['findings']);
	}

	public function testAProjectTooSmallForASpawnedWorkerSpawnsNone(): void
	{
		$log = $this->directory . '/workers.log';
		$run = $this->analyse('small', ['log' => $log, 'spawned' => true, 'thresholds' => false]);
		$jobs = LoggedBuildJob::read($log);

		self::assertNotSame([], $jobs, $run['errorOutput']);
		foreach ($jobs as [$origin]) {
			self::assertSame(LoggedBuildJob::Main, $origin, $run['errorOutput'] . print_r($jobs, true));
		}

		self::assertSame($this->analyse('alone', ['workers' => 1])['findings'], $run['findings']);
	}

	/**
	 * @return iterable<string, array{list<string>}>
	 */
	public static function provideCommandLinePaths(): iterable
	{
		yield 'the configured directory, relative to the working directory' => [['../tree']];
		yield 'a single file' => [['../tree/page_0.php']];
	}

	/**
	 * @param list<string> $paths
	 *
	 * @dataProvider provideCommandLinePaths
	 */
	public function testPathsOnTheCommandLineSpawnAsPathsInTheConfiguration(array $paths): void
	{
		$alone = $this->analyse('alone', ['workers' => 1, 'paths' => $paths]);
		$log = $this->directory . '/workers.log';
		$run = $this->analyse('paths', ['log' => $log, 'spawned' => true, 'paths' => $paths]);
		$jobs = LoggedBuildJob::read($log);
		$dump = $run['errorOutput'] . print_r($jobs, true);

		$byKind = [];
		foreach ($jobs as [$origin, $kind, $file]) {
			self::assertSame(LoggedBuildJob::Spawned, $origin, $dump);
			$byKind[$kind][] = $file;
		}

		self::assertSame(self::universe(), self::sorted($byKind[BuildJob::Facts] ?? []), $dump);
		$walks = array_count_values($byKind[BuildJob::Walk] ?? []);
		for ($page = 0; $page < self::Pages; $page++) {
			self::assertSame(1, $walks['page_' . $page . '.php'] ?? 0, $dump);
		}

		self::assertSame([1], array_keys(array_count_values($walks)), $dump);
		self::assertSame($alone['findings'], $run['findings'], $dump);
		self::assertSame($alone['summaries'], $run['summaries'], $dump);
		$configured = $this->analyse('configured', ['log' => $this->directory . '/configured.log', 'spawned' => true]);
		self::assertSame($configured['summaries'], $run['summaries'], $dump);
		if ($paths === ['../tree']) {
			self::assertSame($configured['findings'], $run['findings'], $dump);
		}
	}

	public function testTheMainProcessRunsAgainTheJobsOfAFailedSpawnedWorker(): void
	{
		$alone = $this->analyse('alone', ['workers' => 1]);
		$log = $this->directory . '/workers.log';
		$run = $this->analyse('failing', ['log' => $log, 'spawned' => true, 'fail' => 'page_0.php']);
		$jobs = LoggedBuildJob::read($log);
		$dump = $run['errorOutput'] . print_r($jobs, true);

		$inMain = [];
		foreach ($jobs as [$origin, $kind, $file]) {
			if ($origin === LoggedBuildJob::Main) {
				$inMain[] = $kind . ' ' . $file;
			}
		}

		self::assertContains(BuildJob::Walk . ' page_0.php', $inMain, $dump);
		self::assertNotContains(BuildJob::Facts . ' page_0.php', $inMain, $dump);
		self::assertStringContainsString(
			'orisai/phpstan-spaghetti: a spawned worker failed (worker ',
			$run['errorOutput'],
		);
		self::assertSame($alone['findings'], $run['findings'], $dump);
		self::assertSame($alone['summaries'], $run['summaries'], $dump);
	}

	/**
	 * @return list<string>
	 */
	private static function universe(): array
	{
		$files = ['functions.php', 'sub.php', 'init.php', 'maintenance.php', 'header.php', 'user_status.php', 'menu.php'];
		$files[] = 'footer.php';
		for ($part = 0; $part < self::Parts; $part++) {
			$files[] = 'part_' . $part . '.php';
		}

		for ($page = 0; $page < self::Pages; $page++) {
			$files[] = 'page_' . $page . '.php';
		}

		return self::sorted($files);
	}

	/**
	 * @param list<string> $files
	 * @return list<string>
	 */
	private static function sorted(array $files): array
	{
		sort($files);

		return $files;
	}

	private static function vendorDirectory(): string
	{
		$vendorDirectory = getenv('COMPOSER_VENDOR_DIR');

		return is_string($vendorDirectory) && $vendorDirectory !== '' ? $vendorDirectory : 'vendor';
	}

	/**
	 * @param array{workers?: int, log?: string, spawned?: bool, thresholds?: bool, paths?: list<string>, fail?: string} $options
	 * @return array{findings: array<string, list<string>>, summaries: string, errorOutput: string}
	 */
	private function analyse(string $name, array $options): array
	{
		$directory = $this->directory . '/' . $name;
		@mkdir($directory, 0777, true);
		$workers = [];
		if (isset($options['log'])) {
			$workers['job'] = '@testLoggedBuildJob';
			if ($options['thresholds'] ?? true) {
				$workers['factsPerSpawnedWorker'] = 4;
				$workers['walksPerSpawnedWorker'] = 2;
			}
		}

		$config = [
			'includes' => [Extension::File],
			'parameters' => [
				'level' => 'max',
				'tmpDir' => $directory . '/tmp',
				'paths' => [$this->directory . '/tree'],
				'parallel' => ['maximumNumberOfProcesses' => 3],
				'orisai' => ['spaghetti' => ['workers' => $options['workers'] ?? null]],
			],
			'services' => [
				'orisai.spaghetti.buildWorkers' => ['arguments' => $workers],
				'testLoggedBuildJob' => [
					'class' => LoggedBuildJob::class,
					'arguments' => [
						'job' => '@orisai.spaghetti.buildJob',
						'log' => $options['log'] ?? $directory . '/unused.log',
						'failSpawnedOn' => $options['fail'] ?? null,
					],
					'autowired' => false,
				],
			],
		];
		file_put_contents($directory . '/phpstan.neon', (string) json_encode($config));

		$process = proc_open(
			[
				PHP_BINARY,
				...($options['spawned'] ?? false ? ['-d', 'disable_functions=pcntl_fork'] : []),
				self::Root . '/' . self::vendorDirectory() . '/bin/phpstan',
				'analyse',
				'--no-progress',
				'--error-format=json',
				'-c',
				$directory . '/phpstan.neon',
				...$options['paths'] ?? [],
			],
			[1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
			$pipes,
			$directory,
		);
		self::assertTrue(is_resource($process));
		$output = (string) stream_get_contents($pipes[1]);
		$errorOutput = (string) stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);
		proc_close($process);

		$jsonStart = strpos($output, '{"totals"');
		self::assertNotFalse($jsonStart, $output . $errorOutput);
		$result = json_decode(substr($output, $jsonStart), true);
		self::assertIsArray($result, $output . $errorOutput);
		self::assertSame([], $result['errors'] ?? null, $output);
		$files = $result['files'] ?? null;
		self::assertTrue(is_array($files));

		$findings = [];
		foreach ($files as $file => $fileResult) {
			self::assertIsString($file);
			self::assertIsArray($fileResult);
			$messages = $fileResult['messages'] ?? [];
			self::assertIsArray($messages);
			foreach ($messages as $message) {
				self::assertIsArray($message);
				$line = $message['line'] ?? null;
				$text = $message['message'] ?? null;
				self::assertIsInt($line);
				self::assertIsString($text);
				$findings[basename($file)][] = $line . ': ' . $text;
			}
		}

		ksort($findings);
		$summaries = glob($directory . '/tmp/orisai-spaghetti/summaries-*.ser');
		self::assertNotFalse($summaries);
		self::assertCount(1, $summaries, $errorOutput);
		$data = unserialize((string) file_get_contents($summaries[0]), ['allowed_classes' => false]);
		self::assertIsArray($data);

		return [
			'findings' => $findings,
			'summaries' => (string) json_encode($data['summaries'] ?? null),
			'errorOutput' => $errorOutput,
		];
	}

}
