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
use function preg_grep;
use function preg_match;
use function preg_quote;
use function preg_replace;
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

	/** @var list<string>|null */
	private static ?array $formFindings = null;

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
	 * @group sibling-output
	 */
	public function testFormsAcrossIncludes(): void
	{
		$expected = [
			'legacy/forms/built/handler.php:10 phpstan.dumpType Dumped type: Nette\\Utils\\ArrayHash',
			'legacy/forms/built/handler.php:11 phpstan.dumpType Dumped type: mixed',
			'legacy/forms/built/handler.php:13 phpstan.dumpType Dumped type: Nette\\Forms\\Controls\\TextInput',
			'legacy/forms/built/handler.php:6 phpstan.dumpType Dumped type: Nette\\Forms\\Form',
			'legacy/forms/built/handler.php:7 orisai.nette.forms.componentShapeDump Nette\\Forms\\Form',
			'legacy/forms/built/handler.php:8 phpstan.dumpType Dumped type: Nette\\ComponentModel\\IComponent',
			'legacy/forms/built/handler.php:9 phpstan.dumpType Dumped type: Nette\\ComponentModel\\IComponent',
			'legacy/forms/built/main.php:10 orisai.nette.forms.componentShapeDump Nette\\Forms\\Form{'
				. ' email: Nette\\Forms\\Controls\\TextInput, send: Nette\\Forms\\Controls\\SubmitButton, }',
			'legacy/forms/built/main.php:12 phpstan.dumpType Dumped type: Nette\\Forms\\Form{email: string, …+unknown(unfollowed_call)}',
			'legacy/forms/built/main.php:13 phpstan.dumpType Dumped type: Nette\\Forms\\Controls\\TextInput',
			"legacy/forms/built/main.php:14 orisai.nette.component.possiblyNoSuchComponent Form component 'late' may not exist.",
			'legacy/forms/built/main.php:14 phpstan.dumpType Dumped type: Nette\\ComponentModel\\IComponent',
			"legacy/forms/built/main.php:15 orisai.nette.component.possiblyNoSuchComponent Form component 'nope' may not exist.",
			'legacy/forms/built/main.php:15 phpstan.dumpType Dumped type: Nette\\ComponentModel\\IComponent',
			'legacy/forms/built/main.php:16 phpstan.dumpType Dumped type: Nette\\Utils\\ArrayHash{email: string, ...<mixed>}',
			'legacy/forms/built/main.php:17 orisai.nette.forms.componentShapeDump Nette\\Forms\\Form{'
				. ' email: Nette\\Forms\\Controls\\TextInput, send: Nette\\Forms\\Controls\\SubmitButton, ...<IComponent>, }',
			'legacy/forms/conditional/handler.php:5 phpstan.dumpType Dumped type: Nette\\ComponentModel\\IComponent',
			"legacy/forms/conditional/main.php:12 orisai.nette.component.possiblyNoSuchComponent Form component 'extra' may not exist.",
			'legacy/forms/conditional/main.php:12 phpstan.dumpType Dumped type: Nette\\ComponentModel\\IComponent',
			'legacy/forms/conditional/main.php:13 phpstan.dumpType Dumped type: Nette\\Forms\\Controls\\TextInput',
			'legacy/forms/early/handler.php:5 phpstan.dumpType Dumped type: Nette\\ComponentModel\\IComponent',
			'legacy/forms/early/handler.php:6 phpstan.dumpType Dumped type: Nette\\ComponentModel\\IComponent',
			'legacy/forms/early/main.php:10 phpstan.dumpType Dumped type: Nette\\Forms\\Controls\\TextInput',
			'legacy/forms/function/handler.php:5 phpstan.dumpType Dumped type: Nette\\Forms\\Form',
			'legacy/forms/function/handler.php:6 phpstan.dumpType Dumped type: Nette\\ComponentModel\\IComponent',
			"legacy/forms/function/main.php:11 orisai.nette.component.possiblyNoSuchComponent Form component 'late' may not exist.",
			'legacy/forms/function/main.php:11 phpstan.dumpType Dumped type: Nette\\ComponentModel\\IComponent',
			'legacy/forms/once/handler.php:5 phpstan.dumpType Dumped type: Nette\\ComponentModel\\IComponent',
			"legacy/forms/once/main.php:10 orisai.nette.component.possiblyNoSuchComponent Form component 'once' may not exist.",
			'legacy/forms/once/main.php:10 phpstan.dumpType Dumped type: Nette\\ComponentModel\\IComponent',
			'legacy/forms/service/main.php:10 orisai.nette.forms.componentShapeDump Nette\\Forms\\Form{'
				. ' agree: Nette\\Forms\\Controls\\Checkbox, email: Nette\\Forms\\Controls\\TextInput,'
				. ' send: Nette\\Forms\\Controls\\SubmitButton, }',
			'legacy/forms/service/main.php:12 phpstan.dumpType Dumped type: Nette\\Forms\\Controls\\Checkbox',
			'legacy/forms/service/main.php:8 phpstan.dumpType Dumped type: Combined\\Forms\\FormControlFactory',
			'legacy/forms/service/main.php:9 phpstan.dumpType Dumped type: Nette\\Forms\\Controls\\TextInput',
			'legacy/forms/service/render.php:11 phpstan.dumpType Dumped type: Nette\\Utils\\ArrayHash',
			'legacy/forms/service/render.php:12 phpstan.dumpType Dumped type: mixed',
			'legacy/forms/service/render.php:5 phpstan.dumpType Dumped type: Nette\\Forms\\Form',
			'legacy/forms/service/render.php:6 phpstan.dumpType Dumped type: Nette\\ComponentModel\\IComponent',
			'legacy/forms/service/render.php:7 phpstan.dumpType Dumped type: Nette\\ComponentModel\\IComponent',
			'legacy/forms/service/render.php:8 phpstan.dumpType Dumped type: Nette\\ComponentModel\\IComponent',
			'legacy/forms/shared/fields.php:5 phpstan.dumpType Dumped type: Nette\\Forms\\Form',
			'legacy/forms/shared/fields.php:6 phpstan.dumpType Dumped type: Nette\\ComponentModel\\IComponent',
			'legacy/forms/shared/fields.php:7 phpstan.dumpType Dumped type: Nette\\ComponentModel\\IComponent',
			'legacy/forms/unrelated/main.php:9 phpstan.dumpType Dumped type: Nette\\Forms\\Controls\\TextInput',
			'legacy/forms/unrelated/main.php:10 phpstan.dumpType Dumped type: Nette\\Utils\\ArrayHash{email: string, ...<mixed>}',
			"legacy/forms/unrelated/main.php:11 orisai.nette.component.possiblyNoSuchComponent Form component 'nope' may not exist.",
			'legacy/forms/unrelated/main.php:11 phpstan.dumpType Dumped type: Nette\\ComponentModel\\IComponent',
		];
		sort($expected);

		self::assertSame($expected, $this->formFindings());
	}

	/**
	 * @group sibling-output
	 */
	public function testGapAnIncludedFileReadsTheIncludersFieldsAsBareComponents(): void
	{
		$findings = $this->formFindings();
		foreach ([
			'built/handler.php:8',
			'service/render.php:6',
			'service/render.php:7',
			'function/handler.php:6',
			'once/handler.php:5',
			'conditional/handler.php:5',
			'early/handler.php:5',
			'shared/fields.php:6',
			'shared/fields.php:7',
		] as $read) {
			self::assertContains(
				"legacy/forms/$read phpstan.dumpType Dumped type: Nette\\ComponentModel\\IComponent",
				$findings,
			);
		}

		self::assertContains(
			'legacy/forms/built/handler.php:7 orisai.nette.forms.componentShapeDump Nette\\Forms\\Form',
			$findings,
		);
	}

	/**
	 * @group sibling-output
	 */
	public function testGapAnIncludedFileReadsANameTheIncludersFormLacksSilently(): void
	{
		$findings = $this->formFindings();
		foreach (['built/handler.php:9', 'service/render.php:8', 'early/handler.php:6'] as $read) {
			self::assertContains(
				"legacy/forms/$read phpstan.dumpType Dumped type: Nette\\ComponentModel\\IComponent",
				$findings,
			);
			self::assertSame(
				[],
				preg_grep('~^legacy/forms/' . preg_quote($read, '~') . ' orisai\.nette\.~', $findings),
			);
		}
	}

	/**
	 * @group sibling-output
	 */
	public function testGapAnIncludedFileReadsTheIncludersValuesUntyped(): void
	{
		$findings = $this->formFindings();
		foreach (['built/handler.php:10', 'service/render.php:11'] as $read) {
			self::assertContains("legacy/forms/$read phpstan.dumpType Dumped type: Nette\\Utils\\ArrayHash", $findings);
		}

		foreach (['built/handler.php:11', 'service/render.php:12'] as $read) {
			self::assertContains("legacy/forms/$read phpstan.dumpType Dumped type: mixed", $findings);
		}
	}

	/**
	 * @group sibling-output
	 */
	public function testGapTheIncluderDoesNotSeeWhatTheIncludedFileAdded(): void
	{
		$findings = $this->formFindings();
		foreach ([
			['built/main.php:14', 'late'],
			['function/main.php:11', 'late'],
			['once/main.php:10', 'once'],
			['conditional/main.php:12', 'extra'],
		] as [$read, $name]) {
			self::assertContains(
				"legacy/forms/$read phpstan.dumpType Dumped type: Nette\\ComponentModel\\IComponent",
				$findings,
			);
			self::assertContains(
				"legacy/forms/$read orisai.nette.component.possiblyNoSuchComponent Form component '$name' may not exist.",
				$findings,
			);
		}
	}

	/**
	 * @group sibling-output
	 */
	public function testGapAnIncludeOpensTheIncludersForm(): void
	{
		$findings = $this->formFindings();
		self::assertContains(
			'legacy/forms/built/main.php:12 phpstan.dumpType Dumped type: Nette\\Forms\\Form{email: string, …+unknown(unfollowed_call)}',
			$findings,
		);
		self::assertContains(
			"legacy/forms/built/main.php:15 orisai.nette.component.possiblyNoSuchComponent Form component 'nope' may not exist.",
			$findings,
		);
		self::assertContains(
			'legacy/forms/built/main.php:16 phpstan.dumpType Dumped type: Nette\\Utils\\ArrayHash{email: string, ...<mixed>}',
			$findings,
		);
		self::assertContains(
			'legacy/forms/unrelated/main.php:10 phpstan.dumpType Dumped type: Nette\\Utils\\ArrayHash{email: string, ...<mixed>}',
			$findings,
		);
		self::assertContains(
			"legacy/forms/unrelated/main.php:11 orisai.nette.component.possiblyNoSuchComponent Form component 'nope' may not exist.",
			$findings,
		);
	}

	/**
	 * @return list<string>
	 */
	private function formFindings(): array
	{
		if (self::$formFindings === null) {
			$findings = [];
			foreach ($this->analyse(true, []) as $finding) {
				if (strpos($finding, 'legacy/forms/') === 0) {
					$findings[] = (string) preg_replace('~\n\s*~', ' ', $finding);
				}
			}

			self::$formFindings = $findings;
		}

		return self::$formFindings;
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
