<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Summary;

use OriPhpstan\Spaghetti\Summary\SummaryBuilder;
use OriPhpstan\Spaghetti\Summary\SummarySalt;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use OriPhpstan\Spaghetti\Summary\WalkCache;
use PHPStan\Testing\PHPStanTestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\OriPhpstan\Spaghetti\Extension;
use Tests\OriPhpstan\Spaghetti\Toolkit\TempDirectory;
use function array_map;
use function array_values;
use function basename;
use function count;
use function file_put_contents;
use function function_exists;
use function getmypid;
use function glob;
use function is_dir;
use function mkdir;
use function pcntl_fork;
use function pcntl_waitpid;
use function posix_kill;
use function range;
use function realpath;
use function rmdir;
use function sha1;
use function sort;
use function sprintf;
use function str_repeat;
use function str_split;
use function substr;
use function time;
use function touch;
use function unlink;
use function usleep;
use const GLOB_ONLYDIR;
use const SIGKILL;

/**
 * @phpstan-import-type Context from SummaryBuilder
 */
final class WalkCacheTest extends PHPStanTestCase
{

	private const Builds = 6;

	private string $directory;

	protected function setUp(): void
	{
		parent::setUp();
		$directory = TempDirectory::inProject('walks');
		if (!is_dir($directory)) {
			mkdir($directory, 0777, true);
		}

		$this->directory = (string) realpath($directory);

		file_put_contents(
			$this->directory . '/page.php',
			"<?php\n\$title = 'Page';\ninclude __DIR__ . '/header.php';\ninclude __DIR__ . '/menu.php';\necho \$menu;\n",
		);
		file_put_contents(
			$this->directory . '/other.php',
			"<?php\n\$title = 'Other';\ninclude __DIR__ . '/menu.php';\n",
		);
		file_put_contents($this->directory . '/header.php', "<?php\n\$heading = \$title . '!';\n");
		file_put_contents($this->directory . '/menu.php', "<?php\n\$menu = [\$title];\n");
	}

	protected function tearDown(): void
	{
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

	public function testAWarmBuildWalksNothingAndAnEditWalksWhatDependsOnIt(): void
	{
		$files = [
			$this->directory . '/header.php',
			$this->directory . '/menu.php',
			$this->directory . '/other.php',
			$this->directory . '/page.php',
		];
		$store = self::getContainer()->getByType(SummaryStore::class);
		$builder = self::getContainer()->getByType(SummaryBuilder::class);

		$store->build($files);
		$cold = $store->all();
		self::assertGreaterThan(0, $builder->getStatistics()['walks']);

		$store->build($files);
		self::assertSame(0, $builder->getStatistics()['walks']);
		self::assertEquals($cold, $store->all());

		file_put_contents($this->directory . '/header.php', "<?php\n\$heading = \$title . '?';\n");
		$store->build($files);
		self::assertSame(1, $builder->getStatistics()['walks'], 'only the edited file: its exit is unchanged');

		file_put_contents($this->directory . '/header.php', "<?php\n\$heading = \$title . '?';\n\$title = 1;\n");
		$store->build($files);
		self::assertSame(
			4,
			$builder->getStatistics()['walks'],
			'the edited file, its includer before and after the file it includes next, and that file',
		);
	}

	public function testAnUndoneEditFindsTheEarlierWalkAndADeletedFileLosesItsWalks(): void
	{
		$files = [
			$this->directory . '/header.php',
			$this->directory . '/menu.php',
			$this->directory . '/other.php',
			$this->directory . '/page.php',
		];
		$store = self::getContainer()->getByType(SummaryStore::class);
		$builder = self::getContainer()->getByType(SummaryBuilder::class);
		$tmpDir = self::getContainer()->getParameter('tmpDir');
		self::assertIsString($tmpDir);
		$walks = self::walkDirectory($tmpDir, $this->directory . '/other.php');

		$store->build($files);
		file_put_contents($this->directory . '/menu.php', "<?php\n\$menu = [\$title, 'more'];\n");
		$store->build($files);
		self::assertGreaterThan(0, $builder->getStatistics()['walks']);

		file_put_contents($this->directory . '/menu.php', "<?php\n\$menu = [\$title];\n");
		$store->build($files);
		self::assertSame(0, $builder->getStatistics()['walks']);
		self::assertFileExists($walks);

		unlink($this->directory . '/other.php');
		unset($files[2]);
		$store->build(array_values($files));
		self::assertFileDoesNotExist($walks);
	}

	public function testABuildDeletesTheTemporaryFilesOfAWorkerThatDiedWritingAWalk(): void
	{
		$files = [$this->directory . '/menu.php', $this->directory . '/other.php'];
		$store = self::getContainer()->getByType(SummaryStore::class);
		$tmpDir = self::getContainer()->getParameter('tmpDir');
		self::assertIsString($tmpDir);
		$walks = self::walkDirectory($tmpDir, $this->directory . '/menu.php');

		$store->build($files);
		$written = glob($walks . '/*.ser');
		self::assertNotFalse($written);
		self::assertNotSame([], $written);
		file_put_contents($written[0] . '.12345.6789abc', 'a:1:{i:0;a:2:{s:8:"cons');
		file_put_contents($written[0] . '.12346.6789abd', 'a:1:{i:0;a:2:{s:8:"cons');
		// Another process's write in progress until it is an hour old.
		touch($written[0] . '.12345.6789abc', time() - 3_601);
		file_put_contents($this->directory . '/menu.php', "<?php\n\$menu = [\$title, 'again'];\n");
		$store->build($files);

		self::assertSame([$written[0] . '.12346.6789abd'], glob($walks . '/*.ser.*'));
		self::assertNotSame([], glob($walks . '/*.ser'));
	}

	public function testAnyBuildDeletesTheWalksOfADeletedFileWhoeverWroteThem(): void
	{
		$root = $this->directory . '/walks';
		$salt = str_repeat('a', 40);
		$files = [];
		foreach (range(1, 4) as $i) {
			$files[$i] = $this->directory . "/f$i.php";
			touch($files[$i]);
		}

		$first = new WalkCache($root, $salt);
		$second = new WalkCache($root, $salt);
		self::put($first, $files[1]);
		self::put($second, $files[2]);
		$second->finish();
		self::put($first, $files[3]);
		$first->finish();
		self::put($second, $files[4]);
		self::assertSame(self::directories($root, $salt, [1, 2, 3, 4]), self::listed($root));

		// The second build is killed before it finishes: no build ever names the fourth file again.
		unlink($files[2]);
		unlink($files[3]);
		unlink($files[4]);
		(new WalkCache($root, $salt))->finish();
		self::assertSame(self::directories($root, $salt, [1]), self::listed($root));
	}

	public function testABuildKeepsTheGenerationsBuiltWithinTheLastHourBesidesTheNewestFourUpToEight(): void
	{
		$root = $this->directory . '/walks';
		$ages = ['a' => 7_200, 'b' => 1_800, 'c' => 60, 'd' => 50, 'e' => 40, 'f' => 30];
		foreach ($ages as $letter => $age) {
			new WalkCache($root, str_repeat($letter, 40));
			file_put_contents($root . '/' . str_repeat($letter, 16) . '/built', sprintf('%.6F', time() - $age));
		}

		(new WalkCache($root, str_repeat('g', 40)))->finish();
		self::assertSame(self::generations('bcdefg'), self::generationsIn($root), 'the one older than an hour goes');

		foreach (['h', 'i', 'j'] as $letter) {
			(new WalkCache($root, str_repeat($letter, 40)))->finish();
		}

		self::assertSame(self::generations('cdefghij'), self::generationsIn($root), 'eight at most, the oldest go');
	}

	public function testParallelBuildsInOneDirectoryLoseNoWalkAndKeepNoStaleOne(): void
	{
		if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
			self::markTestSkipped('Forking needs the pcntl and posix extensions.');
		}

		$root = $this->directory . '/walks';
		$directory = $this->directory;
		foreach (range(0, self::Builds - 1) as $build) {
			foreach (range(0, 2) as $i) {
				touch(self::buildFile($directory, $build, $i));
			}
		}

		$this->inParallel('first', static function (int $build) use ($root, $directory): void {
			$cache = new WalkCache($root, self::buildSalt($build));
			foreach (range(0, 2) as $i) {
				self::put($cache, self::buildFile($directory, $build, $i));
			}

			$cache->finish();
		});
		self::assertSame(self::buildDirectories($root, $directory, [0, 1, 2]), self::listed($root));

		foreach (range(0, self::Builds - 1) as $build) {
			unlink(self::buildFile($directory, $build, 0));
		}

		$this->inParallel('second', static function (int $build) use ($root, $directory): void {
			$cache = new WalkCache($root, self::buildSalt($build));
			self::put($cache, self::buildFile($directory, $build, 1));
			$cache->finish();
		});
		self::assertSame(self::buildDirectories($root, $directory, [1, 2]), self::listed($root));
	}

	private static function buildSalt(int $build): string
	{
		return str_repeat($build % 2 === 0 ? 'a' : 'b', 40);
	}

	private static function buildFile(string $directory, int $build, int $i): string
	{
		return $directory . "/b{$build}f$i.php";
	}

	/**
	 * @param list<int> $numbers
	 * @return list<string>
	 */
	private static function buildDirectories(string $root, string $directory, array $numbers): array
	{
		$directories = [];
		foreach (range(0, self::Builds - 1) as $build) {
			foreach ($numbers as $i) {
				$directories[] = $root . '/' . substr(self::buildSalt($build), 0, 16) . '/'
					. sha1(self::buildFile($directory, $build, $i));
			}
		}

		sort($directories);

		return $directories;
	}

	/**
	 * @param callable(int): void $build
	 */
	private function inParallel(string $round, callable $build): void
	{
		$barrier = $this->directory . '/barrier-' . $round;
		mkdir($barrier);
		$children = [];
		foreach (range(0, self::Builds - 1) as $i) {
			$pid = pcntl_fork();
			self::assertNotSame(-1, $pid);
			if ($pid === 0) {
				touch($barrier . '/' . $i);
				while (count((array) glob($barrier . '/[0-9]*')) < self::Builds) {
					usleep(100);
				}

				try {
					$build($i);
					touch($barrier . '/done-' . $i);
				} finally {
					// Ends the copy of the test process without its shutdown functions and destructors.
					posix_kill((int) getmypid(), SIGKILL);
				}
			}

			$children[] = $pid;
		}

		foreach ($children as $pid) {
			pcntl_waitpid($pid, $status);
		}

		foreach (range(0, self::Builds - 1) as $i) {
			self::assertFileExists($barrier . '/done-' . $i);
		}
	}

	private static function put(WalkCache $cache, string $file): void
	{
		$key = sha1('key');
		$lock = $cache->lock($file, $key);
		$cache->put($file, $key, [], self::walk());
		$cache->unlock($lock);
	}

	/**
	 * @return Context
	 */
	private static function walk(): array
	{
		return [
			'entry' => [],
			'included' => false,
			'result' => ['exit' => [], 'includeType' => 'int', 'requires' => [], 'ends' => [], 'touched' => []],
			'header' => [],
			'outputs' => [],
			'invalidOutputs' => [],
			'resolved' => [],
			'digest' => '',
			'dependencies' => ['files' => [], 'packages' => [], 'absent' => []],
			'typedWrites' => [],
			'typedCertain' => [],
			'defines' => [],
			'lineTypes' => [],
			'names' => [],
			'optional' => [],
		];
	}

	/**
	 * @param list<int> $numbers
	 * @return list<string>
	 */
	private function directories(string $root, string $salt, array $numbers): array
	{
		$directories = [];
		foreach ($numbers as $number) {
			$directories[] = $root . '/' . substr($salt, 0, 16) . '/' . sha1($this->directory . "/f$number.php");
		}

		sort($directories);

		return $directories;
	}

	/**
	 * @return list<string> the walked files' directories, each asserted to hold its walk
	 */
	private static function listed(string $root): array
	{
		$directories = glob($root . '/*/*', GLOB_ONLYDIR);
		self::assertNotFalse($directories);
		foreach ($directories as $directory) {
			self::assertFileExists($directory . '/' . sha1('key') . '.ser');
		}

		sort($directories);

		return $directories;
	}

	/**
	 * @return list<string>
	 */
	private static function generations(string $letters): array
	{
		$generations = [];
		foreach (str_split($letters) as $letter) {
			$generations[] = str_repeat($letter, 16);
		}

		return $generations;
	}

	/**
	 * @return list<string>
	 */
	private static function generationsIn(string $root): array
	{
		$directories = glob($root . '/*', GLOB_ONLYDIR);
		self::assertNotFalse($directories);
		$generations = array_map(static fn (string $directory): string => basename($directory), $directories);
		sort($generations);

		return $generations;
	}

	private static function walkDirectory(string $tmpDir, string $file): string
	{
		$salt = self::getContainer()->getByType(SummarySalt::class)->walks();

		return $tmpDir . '/orisai-spaghetti/walks/' . substr($salt, 0, 16) . '/' . sha1($file);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return Extension::configs();
	}

}
