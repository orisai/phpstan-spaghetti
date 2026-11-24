<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Integration;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use function copy;
use function dirname;
use function fclose;
use function file_put_contents;
use function getenv;
use function getmypid;
use function implode;
use function is_array;
use function is_dir;
use function is_resource;
use function is_string;
use function json_decode;
use function mkdir;
use function preg_match;
use function proc_close;
use function proc_open;
use function realpath;
use function rmdir;
use function sort;
use function stream_get_contents;
use function strlen;
use function strpos;
use function substr;
use function unlink;
use const PHP_BINARY;

/**
 * The application of the trial has orisai/phpstan-nette installed as well: its extension with this one, on presenters,
 * controls and Latte templates next to legacy scripts that include each other and are included from component methods.
 */
final class CombinedExtensionsTest extends TestCase
{

	private const Root = __DIR__ . '/../..';

	private const Fixture = __DIR__ . '/Fixtures/Combined';

	private string $directory;

	protected function setUp(): void
	{
		$this->directory = self::Root . '/var/tests/combined-' . getmypid();
		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator(self::Fixture, RecursiveDirectoryIterator::SKIP_DOTS),
		);
		foreach ($iterator as $file) {
			if ($file instanceof SplFileInfo) {
				$target = $this->directory . '/project' . substr($file->getPathname(), strlen(self::Fixture));
				@mkdir(dirname($target), 0777, true);
				copy($file->getPathname(), $target);
			}
		}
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
	 * @return iterable<string, array{list<string>}>
	 */
	public static function provideRuns(): iterable
	{
		yield 'in workers' => [[]];
		yield 'in the main process' => [['--debug']];
	}

	/**
	 * @param list<string> $options
	 *
	 * @dataProvider provideRuns
	 */
	public function testTheSiblingsFindingsDoNotChange(array $options): void
	{
		$with = $this->analyse(true, $options);
		$without = $this->analyse(false, $options);

		$leaks = [];
		foreach ($with as $finding) {
			if (preg_match(
				'~Seed|(?<!Tests\\\\)OriPhpstan\\\\Spaghetti|enterMaybe|leaveMaybe|leaveFlags|orisai\.spaghetti\.(synthetic|include)|_ as;~',
				$finding,
			) === 1) {
				$leaks[] = $finding;
			}
		}

		self::assertSame([], $leaks, implode("\n", $leaks));

		self::assertSame(self::outsideLegacy($without), self::outsideLegacy($with));

		// The sibling traced the control's method past the include and its markers (the component rules of the presenter
		// report only with the newer Nette versions, the comparison above covers them).
		self::assertContains('app/menu.latte:2 property.nonObject Cannot access property $items on int.', $with);

		// This extension followed the includes.
		self::assertContains('legacy/page.php:7 property.nonObject Cannot access property $items on int.', $with);
		self::assertContains('legacy/page.php:7 property.nonObject Cannot access property $items on mixed.', $without);
	}

	/**
	 * @param list<string> $findings
	 * @return list<string>
	 */
	private static function outsideLegacy(array $findings): array
	{
		$outside = [];
		foreach ($findings as $finding) {
			if (strpos($finding, 'legacy/') !== 0 && strpos($finding, ' orisai.spaghetti.') === false) {
				$outside[] = $finding;
			}
		}

		return $outside;
	}

	/**
	 * @param list<string> $options
	 * @return list<string>
	 */
	private function analyse(bool $withSpaghetti, array $options): array
	{
		$root = realpath(self::Root);
		self::assertIsString($root);
		$vendorDirectory = getenv('COMPOSER_VENDOR_DIR');
		$vendorDirectory = $root . '/' . (is_string(
			$vendorDirectory,
		) && $vendorDirectory !== '' ? $vendorDirectory : 'vendor');
		$name = $withSpaghetti ? 'with' : 'without';
		file_put_contents(
			$this->directory . "/$name.neon",
			"includes:\n\t- $vendorDirectory/orisai/phpstan-nette/extension.neon\n"
			. ($withSpaghetti ? "\t- $root/extension.neon\n" : '')
			. "\nparameters:\n\tlevel: max\n\ttmpDir: tmp-$name\n\tfileExtensions: [php, latte]\n"
			. "\tpaths:\n\t\t- project/app\n\t\t- project/legacy\n"
			. "\torisai:\n\t\tnette:\n\t\t\tlatte:\n\t\t\t\tenabled: true\n",
		);

		$process = proc_open(
			[
				PHP_BINARY,
				$vendorDirectory . '/bin/phpstan',
				'analyse',
				'--no-progress',
				'--error-format=json',
				'-c',
				"../$name.neon",
				...$options,
			],
			[1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
			$pipes,
			$this->directory . '/project',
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
		self::assertIsArray($result);
		self::assertSame([], $result['errors'] ?? null, $name . ': ' . $output);
		$files = $result['files'] ?? null;
		self::assertTrue(is_array($files));

		$project = realpath($this->directory . '/project');
		self::assertIsString($project);
		$findings = [];
		foreach ($files as $file => $fileResult) {
			self::assertIsString($file);
			self::assertIsArray($fileResult);
			$messages = $fileResult['messages'] ?? [];
			self::assertIsArray($messages);
			foreach ($messages as $message) {
				self::assertIsArray($message);
				$line = $message['line'] ?? 0;
				$identifier = $message['identifier'] ?? '';
				$text = $message['message'] ?? '';
				self::assertIsInt($line);
				self::assertIsString($identifier);
				self::assertIsString($text);
				$findings[] = substr($file, strlen($project) + 1) . ':' . $line . ' ' . $identifier . ' ' . $text;
			}
		}

		sort($findings);

		return $findings;
	}

}
