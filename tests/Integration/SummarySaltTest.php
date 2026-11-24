<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Integration;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use function exec;
use function fclose;
use function file_put_contents;
use function getmypid;
use function glob;
use function is_dir;
use function is_resource;
use function json_decode;
use function mkdir;
use function proc_close;
use function proc_open;
use function realpath;
use function rmdir;
use function stream_get_contents;
use function unlink;
use const PHP_BINARY;

/**
 * The summaries are kept under what they depend on: loading a PHP extension changes nothing unless a script names one of
 * its symbols, and neither does the number of summary workers.
 */
final class SummarySaltTest extends TestCase
{

	private const Root = __DIR__ . '/../..';

	private string $directory;

	protected function setUp(): void
	{
		exec(
			PHP_BINARY . ' -d extension=spx.so -r "exit(extension_loaded(\'spx\') ? 0 : 1);" 2>/dev/null',
			$output,
			$code,
		);
		if ($code !== 0) {
			self::markTestSkipped('The spx extension is not installed.');
		}

		$this->directory = self::Root . '/var/tests/salt-' . getmypid();
		@mkdir($this->directory . '/scripts', 0777, true);
		file_put_contents($this->directory . '/scripts/page.php', "<?php\n\$x = 1;\ninclude __DIR__ . '/part.php';\n");
		file_put_contents($this->directory . '/scripts/part.php', "<?php\n\$y = \$x + 1;\n");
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

	public function testAnExtensionNoScriptUsesChangesNothing(): void
	{
		self::assertGreaterThan(0, $this->build(1, false)['statistics']['walks']);
		self::assertSame(0, $this->build(1, true)['statistics']['walks']);
		self::assertSame(0, $this->build(4, false)['statistics']['walks']);
		self::assertCount(1, $this->summaryFiles());
	}

	public function testAnExtensionAScriptUsesSaltsTheSummaries(): void
	{
		file_put_contents($this->directory . '/scripts/part.php', "<?php\n\$y = \$x + 1;\nspx_profiler_stop();\n");

		$without = $this->build(1, false);
		$with = $this->build(1, true);
		self::assertGreaterThan(0, $with['statistics']['walks']);
		self::assertCount(2, $this->summaryFiles());
		self::assertSame(0, $this->build(1, false)['statistics']['walks']);
		self::assertSame($without['summaries'], $this->build(1, false)['summaries']);
	}

	/**
	 * @return list<string>
	 */
	private function summaryFiles(): array
	{
		$files = glob($this->directory . '/tmp/orisai-spaghetti/summaries-*.ser');

		return $files !== false ? $files : [];
	}

	/**
	 * @return array{summaries: string, statistics: array{walks: int}}
	 */
	private function build(int $workers, bool $spx): array
	{
		$process = proc_open(
			[
				PHP_BINARY,
				...($spx ? ['-d', 'extension=spx.so'] : []),
				__DIR__ . '/build-summaries.php',
				$this->directory . '/tmp',
				(string) $workers,
				(string) realpath($this->directory . '/scripts'),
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

		/** @var array{summaries: string, statistics: array{walks: int}} $result */
		$result = json_decode($output, true);

		return $result;
	}

}
