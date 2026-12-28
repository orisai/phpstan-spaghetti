<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Integration;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\OriPhpstan\Spaghetti\Toolkit\StoreContents;
use Tests\OriPhpstan\Spaghetti\Toolkit\TempDirectory;
use function array_diff;
use function array_slice;
use function array_values;
use function basename;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function function_exists;
use function glob;
use function is_dir;
use function is_resource;
use function is_string;
use function json_decode;
use function min;
use function mkdir;
use function proc_close;
use function proc_open;
use function realpath;
use function rmdir;
use function sha1;
use function sort;
use function sprintf;
use function stream_get_contents;
use function strlen;
use function substr;
use function unlink;
use const FILE_APPEND;
use const GLOB_ONLYDIR;
use const PHP_BINARY;

/**
 * @phpstan-type Build array{summaries: string, files: int, builds: int, statistics: array{walks: int, contexts: int, cacheHits: int, factMisses: int, forks: int}}
 */
final class StoreReuseTest extends TestCase
{

	private string $directory;

	protected function setUp(): void
	{
		$this->directory = TempDirectory::inProject('store-reuse');
		@mkdir($this->directory . '/tree', 0777, true);
		@mkdir($this->directory . '/code', 0777, true);
		$this->directory = (string) realpath($this->directory);
		foreach (['first', 'second'] as $page) {
			file_put_contents(
				$this->directory . "/tree/$page.php",
				"<?php\n\$x = 1;\ninclude __DIR__ . '/chain.php';\ninclude __DIR__ . '/later.php';\necho \$y;\n",
			);
		}

		file_put_contents($this->directory . '/tree/chain.php', "<?php\ninclude __DIR__ . '/deep.php';\n");
		file_put_contents($this->directory . '/tree/deep.php', "<?php\n\$y = \$x + 1;\n");
		file_put_contents($this->directory . '/tree/later.php', "<?php\n\$z = 1;\n");
		file_put_contents($this->directory . '/code/src.php', "<?php\n");
		file_put_contents(
			$this->directory . '/code.neon',
			"services:\n\torisai.spaghetti.summarySalt:\n\t\targuments:\n\t\t\tcodeRoots:\n\t\t\t\t- "
			. $this->directory . "/code\n",
		);
	}

	protected function tearDown(): void
	{
		if (!isset($this->directory) || !is_dir($this->directory)) {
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
	 * @return iterable<string, array{string}>
	 */
	public static function provideWorkers(): iterable
	{
		yield 'one process' => ['1'];
		yield 'workers' => ['4'];
	}

	public function testWhatAPageDoesAfterItsLastIncludeIsNotWalked(): void
	{
		file_put_contents($this->directory . '/tree/total.php', "<?php\nfunction total(): int\n{\n\treturn 1;\n}\n");
		file_put_contents($this->directory . '/tree/first.php', "\$total = total();\n", FILE_APPEND);
		$this->build('warm', '1');
		file_put_contents(
			$this->directory . '/tree/total.php',
			"<?php\nfunction total(): string\n{\n\treturn '';\n}\n",
		);

		self::assertSame(0, $this->build('warm', '1')['statistics']['walks']);

		file_put_contents($this->directory . '/tree/first.php', "include __DIR__ . '/later.php';\n", FILE_APPEND);
		$this->build('warm', '1');
		file_put_contents($this->directory . '/tree/total.php', "<?php\nfunction total(): int\n{\n\treturn 1;\n}\n");

		self::assertSame(1, $this->build('warm', '1')['statistics']['walks']);
	}

	/**
	 * @dataProvider provideWorkers
	 */
	public function testAnEditAfterACachedChainKeepsTheChainReached(string $workers): void
	{
		$this->requireForking($workers);
		$this->build('warm', $workers);
		file_put_contents($this->directory . '/tree/later.php', "\$z = 2;\n", FILE_APPEND);
		$rebuilt = $this->build('warm', $workers);

		self::assertSame(1, $rebuilt['builds']);
		self::assertSame(1, $rebuilt['statistics']['walks']);
		self::assertSame($this->build('cold', '1')['summaries'], $rebuilt['summaries']);
		self::assertSame([['x' => ['1', true]], true], $this->summaryOf('warm', 'deep.php'));
	}

	public function testAFileIsWalkedOnceWhateverOnceIncludesItDoesNotContainRanBeforeIt(): void
	{
		file_put_contents($this->directory . '/tree/library.php', "<?php\n");
		foreach (['first', 'second'] as $page) {
			$once = $page === 'first' ? "include_once __DIR__ . '/library.php';\n" : '';
			file_put_contents(
				$this->directory . "/tree/$page.php",
				"<?php\n{$once}\$x = 1;\ninclude __DIR__ . '/chain.php';\ninclude __DIR__ . '/using.php';\n",
			);
		}

		file_put_contents(
			$this->directory . '/tree/using.php',
			"<?php\ninclude __DIR__ . '/deep.php';\ninclude_once __DIR__ . '/library.php';\n",
		);
		$this->build('flags', '1');

		self::assertSame([['x' => ['1', true]], true], $this->summaryOf('flags', 'deep.php'));
		self::assertCount(1, $this->glob($this->walkDirectory('flags', 'chain.php') . '/*.ser'));
		self::assertCount(1, $this->glob($this->walkDirectory('flags', 'deep.php') . '/*.ser'));
		self::assertCount(
			3,
			$this->glob($this->walkDirectory('flags', 'using.php') . '/*.ser'),
			'one per value of the flag of the library, one for their union',
		);
	}

	public function testAFileIsWalkedOnceForAllClassesIncludingItUnlessItUsesTheirObject(): void
	{
		foreach (['First', 'Second'] as $class) {
			file_put_contents(
				$this->directory . "/tree/$class.php",
				"<?php\nfinal class $class\n{\n\tpublic function render(): void\n\t{\n"
				. "\t\t\$x = 1;\n\t\tinclude __DIR__ . '/chain.php';\n\t\tinclude __DIR__ . '/template.php';\n\t}\n}\n",
			);
		}

		file_put_contents($this->directory . '/tree/template.php', "<?php\ninclude __DIR__ . '/object.php';\n");
		file_put_contents($this->directory . '/tree/object.php', "<?php\necho get_class(\$this);\n");
		$this->build('object', '1');

		self::assertSame([['x' => ['1', true]], true], $this->summaryOf('object', 'deep.php'));
		self::assertCount(1, $this->glob($this->walkDirectory('object', 'deep.php') . '/*.ser'));
		self::assertSame([['this' => ['First|Second', true]], true], $this->summaryOf('object', 'template.php'));
		self::assertCount(3, $this->glob($this->walkDirectory('object', 'object.php') . '/*.ser'));
	}

	/**
	 * @dataProvider provideWorkers
	 */
	public function testTheWalksOfAKilledBuildGiveTheColdSummaries(string $workers): void
	{
		$this->requireForking($workers);
		$this->build('killed', $workers);
		$store = $this->directory . '/killed/orisai-spaghetti';
		foreach ($this->glob($store . '/summaries-*.ser') as $file) {
			unlink($file);
		}

		$later = $this->walkDirectory('killed', 'later.php');
		foreach ($this->glob($later . '/*.ser') as $file) {
			unlink($file);
		}

		$rebuilt = $this->build('killed', $workers);
		self::assertSame(1, $rebuilt['statistics']['walks']);
		self::assertSame($this->build('cold', '1')['summaries'], $rebuilt['summaries']);
		self::assertSame([['x' => ['1', true]], true], $this->summaryOf('killed', 'deep.php'));
	}

	public function testAnotherCodeIdentityReusesNoStore(): void
	{
		$cold = $this->build('code', '1', true);
		self::assertSame(0, $this->build('code', '1', true)['builds']);

		file_put_contents($this->directory . '/code/src.php', "// changed\n", FILE_APPEND);
		$rebuilt = $this->build('code', '1', true);
		self::assertSame(1, $rebuilt['builds']);
		self::assertSame(0, $rebuilt['statistics']['cacheHits']);
		self::assertSame($cold['statistics']['walks'], $rebuilt['statistics']['walks']);
		self::assertSame(5, $rebuilt['statistics']['factMisses']);
		self::assertSame($cold['summaries'], $rebuilt['summaries']);
		self::assertCount(2, $this->glob($this->directory . '/code-tmp/orisai-spaghetti/summaries-*.ser'));
		self::assertCount(2, $this->glob($this->directory . '/code-tmp/orisai-spaghetti/facts-*.ser'));
	}

	public function testDamagedStoreFilesReadAsEmpty(): void
	{
		$cold = $this->build('damaged', '1');
		$store = $this->directory . '/damaged/orisai-spaghetti';
		$files = [
			...$this->glob($store . '/summaries-*.ser'),
			...$this->glob($store . '/facts-*.ser'),
			...$this->glob($store . '/walks/*/*/*.ser'),
		];
		self::assertCount(2 + 5, $files);
		foreach ($files as $file) {
			$contents = (string) file_get_contents($file);
			file_put_contents($file, substr($contents, 0, (int) (strlen($contents) / 2)));
		}

		$rebuilt = $this->build('damaged', '1');
		self::assertSame(1, $rebuilt['builds']);
		self::assertSame(0, $rebuilt['statistics']['cacheHits']);
		self::assertSame(5, $rebuilt['statistics']['factMisses']);
		self::assertSame($cold['statistics']['walks'], $rebuilt['statistics']['walks']);
		self::assertSame($cold['summaries'], $rebuilt['summaries']);
		self::assertSame(0, $this->build('damaged', '1')['builds']);
	}

	public function testStoresOfOtherIdentitiesArePruned(): void
	{
		$store = $this->directory . '/code-tmp/orisai-spaghetti';
		$generations = [];
		for ($identity = 1; $identity <= 6; $identity++) {
			file_put_contents($this->directory . '/code/src.php', "// $identity\n", FILE_APPEND);
			if ($identity === 6) {
				file_put_contents($store . '/summaries-0000000000000000.ser.123', 'a:1:{');
				file_put_contents($store . '/facts-0000000000000000.ser.123', 'a:1:{');
			}

			$before = $this->glob($store . '/walks/*', GLOB_ONLYDIR);
			// Built over an hour ago: a build keeps only the newest four of those.
			foreach ($before as $generation) {
				$built = $generation . '/built';
				file_put_contents($built, sprintf('%.6F', (float) file_get_contents($built) - 3_601));
			}

			$this->build('code', '1', true);
			$after = $this->glob($store . '/walks/*', GLOB_ONLYDIR);
			$generations = [...$generations, ...array_values(array_diff($after, $before))];
			self::assertCount(min($identity, 4), $this->glob($store . '/summaries-*.ser'));
			self::assertCount(min($identity, 4), $this->glob($store . '/facts-*.ser'));
			self::assertCount(min($identity, 4), $after);
			// Five files, a walk each.
			self::assertCount(5 * min($identity, 4), $this->glob($store . '/walks/*/*/*.ser'));
		}

		self::assertSame([], $this->glob($store . '/*.ser.*'));
		self::assertCount(6, $generations);
		self::assertDirectoryDoesNotExist($generations[0]);
		self::assertDirectoryDoesNotExist($generations[1]);
		$kept = array_slice($generations, 2);
		sort($kept);
		self::assertSame($kept, $this->glob($store . '/walks/*', GLOB_ONLYDIR));
		self::assertCount(
			4,
			$this->glob($store . '/walks/*/' . basename($this->walkDirectory('code-tmp', 'deep.php'))),
		);
	}

	public function testABuildDropsTheWalksOfTheLayoutWithoutGenerations(): void
	{
		$walks = $this->directory . '/layout/orisai-spaghetti/walks';
		@mkdir($walks . '/' . sha1($this->directory . '/tree/deep.php'), 0777, true);
		file_put_contents(
			$walks . '/' . sha1($this->directory . '/tree/deep.php') . '/' . sha1('key') . '.ser',
			'a:0:{}',
		);
		$this->build('layout', '1');

		self::assertCount(1, $this->glob($walks . '/*', GLOB_ONLYDIR));
		self::assertCount(5, $this->glob($walks . '/*/*/*.ser'));
	}

	private function requireForking(string $workers): void
	{
		if ($workers !== '1' && (!function_exists('pcntl_fork') || !function_exists('posix_kill'))) {
			self::markTestSkipped('Forking needs the pcntl and posix extensions.');
		}
	}

	private function walkDirectory(string $name, string $file): string
	{
		$directories = glob($this->directory . '/' . $name . '/orisai-spaghetti/walks/*/*', GLOB_ONLYDIR);
		foreach ($directories !== false ? $directories : [] as $directory) {
			$path = @file_get_contents($directory . '/file');
			if (is_string($path) && basename($path) === $file) {
				return $directory;
			}
		}

		self::fail('No walks of ' . $file);
	}

	/**
	 * @return array{mixed, mixed}
	 */
	private function summaryOf(string $name, string $file): array
	{
		$stores = $this->glob($this->directory . '/' . $name . '/orisai-spaghetti/summaries-*.ser');
		self::assertCount(1, $stores);
		$summaries = StoreContents::of($stores[0])['summaries'];
		self::assertIsArray($summaries);
		foreach ($summaries as $path => $summary) {
			if (basename((string) $path) === $file) {
				self::assertIsArray($summary);

				return [$summary['entry'] ?? null, $summary['included'] ?? null];
			}
		}

		self::fail('No summary of ' . $file);
	}

	/**
	 * @return list<string>
	 */
	private function glob(string $pattern, int $flags = 0): array
	{
		$files = glob($pattern, $flags);
		$files = $files !== false ? $files : [];
		sort($files);

		return $files;
	}

	/**
	 * @return Build
	 *
	 * @phpstan-impure
	 */
	private function build(string $name, string $workers, bool $code = false): array
	{
		$process = proc_open(
			[
				PHP_BINARY,
				__DIR__ . '/build-summaries.php',
				$this->directory . '/' . ($code ? $name . '-tmp' : $name),
				$workers,
				...($code ? ['--include=' . $this->directory . '/code.neon'] : []),
				$this->directory . '/tree',
			],
			[1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
			$pipes,
		);
		self::assertTrue(is_resource($process));
		$output = (string) stream_get_contents($pipes[1]);
		$errorOutput = (string) stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);
		self::assertSame(0, proc_close($process), $output . $errorOutput);

		/** @phpstan-var Build $result */
		$result = (array) json_decode($output, true);

		return $result;
	}

}
