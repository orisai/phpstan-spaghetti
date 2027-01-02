<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Integration;

use PHPUnit\Framework\TestCase;
use Tests\OriPhpstan\Spaghetti\Toolkit\TempDirectory;
use function array_diff;
use function array_filter;
use function array_values;
use function basename;
use function copy;
use function dirname;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function getenv;
use function glob;
use function is_array;
use function is_dir;
use function is_resource;
use function is_string;
use function json_decode;
use function mkdir;
use function proc_close;
use function proc_open;
use function sort;
use function sprintf;
use function stream_get_contents;
use function strlen;
use function strpos;
use function substr;
use const PHP_BINARY;

/**
 * The fix of a header variable nothing reads, applied by `phpstan analyse --fix` to a copy of the fixtures.
 */
final class CliHeaderFixTest extends TestCase
{

	private const Root = __DIR__ . '/../..';

	private const Fixtures = __DIR__ . '/Fixtures/HeaderFix';

	private const Unused = 'orisai.spaghetti.headerVariableUnused';

	private string $directory;

	protected function setUp(): void
	{
		$this->directory = TempDirectory::inProject('cli-header-fix');
	}

	public function testFixRemovesTheTagsAndNothingElse(): void
	{
		$this->prepare('src');
		self::assertCount(22, array_filter($this->findings(), static fn (array $finding): bool => $finding[1]));

		$this->phpstan(['--fix']);
		self::assertSame(self::sources(self::Fixtures . '/expected'), self::sources($this->directory . '/src'));
		self::assertSame([], $this->findings());

		self::assertStringContainsString('No fixable errors found', $this->phpstan(['--fix']));
		self::assertSame(self::sources(self::Fixtures . '/expected'), self::sources($this->directory . '/src'));
	}

	public function testFixIgnoredRemovesTheTagsAndTheirBaselineEntries(): void
	{
		$this->prepare('src');
		$this->phpstan(['--generate-baseline=baseline.neon']);
		self::assertStringContainsString(self::Unused, $this->baseline());

		self::assertStringContainsString('No fixable errors found', $this->phpstan(['--fix']));
		self::assertSame(self::sources(self::Fixtures . '/src'), self::sources($this->directory . '/src'));

		$this->phpstan(['--fix-ignored']);
		self::assertSame(self::sources(self::Fixtures . '/expected'), self::sources($this->directory . '/src'));
		self::assertStringNotContainsString(self::Unused, $this->baseline());
		self::assertSame([], $this->findings());
	}

	/**
	 * @return iterable<string, array{string, string}>
	 */
	public static function provideIgnored(): iterable
	{
		yield 'the first' => ['unused', "<?php\n/**\n * @var int \$unused\n */\n\necho 'Text';\n"];
		yield 'the last' => ['used', "<?php\n/**\n * @var string \$used\n */\n\necho 'Text';\n"];
	}

	/**
	 * @dataProvider provideIgnored
	 */
	public function testATagWithAnIgnoredFindingStays(string $variable, string $expected): void
	{
		$this->prepare('src');
		file_put_contents(
			$this->directory . '/baseline.neon',
			sprintf(
				"parameters:\n\tignoreErrors:\n\t\t-\n\t\t\tmessage: '~^Variable \\$%s declared~'\n\t\t\tpath: src/several_only.php\n",
				$variable,
			),
		);

		$this->phpstan(['--fix']);
		self::assertSame($expected, file_get_contents($this->directory . '/src/several_only.php'));
	}

	public function testAFixGivesNoNewFinding(): void
	{
		$this->prepare('sites');
		$before = $this->findings();
		$fixable = [];
		foreach ($before as [$message, $isFixable]) {
			if ($isFixable) {
				$fixable[] = substr($message, 0, (int) strpos($message, ' declared'));
			}
		}

		self::assertSame(
			[
				'certain.php: Variable $certain',
				'licence.php: Variable $licensed',
				'output.php: Variable $both',
				'outputs.php: Variable $removable',
				'outside_reading_nothing.php: Variable $unreadOutside',
				'passed.php: Variable $passed',
				'written.php: Variable $written',
			],
			$fixable,
		);

		$this->phpstan(['--fix']);
		$after = $this->findings();
		self::assertSame([], array_values(array_diff(self::messages($after), self::messages($before))));
		// Its tag goes in a later round, once the file it includes declares the variable no longer.
		self::assertSame(
			"<?php\ninclude __DIR__ . '/passed.php';\n",
			file_get_contents($this->directory . '/sites/passing.php'),
		);
		self::assertSame([], array_filter($after, static fn (array $finding): bool => $finding[1]));
	}

	private function prepare(string $sources): void
	{
		foreach (['', '/outside'] as $subdirectory) {
			$files = glob(self::Fixtures . '/' . $sources . $subdirectory . '/*.php');
			self::assertNotFalse($files);
			foreach ($files as $file) {
				$target = $this->directory . '/' . substr($file, strlen(self::Fixtures) + 1);
				if (!is_dir(dirname($target))) {
					mkdir(dirname($target), 0777, true);
				}

				copy($file, $target);
			}
		}

		file_put_contents($this->directory . '/baseline.neon', '');
		file_put_contents(
			$this->directory . '/phpstan.neon',
			"includes:\n\t- " . self::Root . "/extension.neon\n\t- baseline.neon\n\nparameters:\n\tlevel: 2\n\tprojectType: closed\n\ttmpDir: tmp\n"
			. "\tpaths:\n\t\t- " . $sources . "\n\texcludePaths:\n\t\t- */outside/*\n",
		);
	}

	private function baseline(): string
	{
		return (string) file_get_contents($this->directory . '/baseline.neon');
	}

	/**
	 * @return array<string, string>
	 */
	private static function sources(string $directory): array
	{
		$files = glob($directory . '/*.php');
		self::assertNotFalse($files);
		$sources = [];
		foreach ($files as $file) {
			$sources[basename($file)] = (string) file_get_contents($file);
		}

		return $sources;
	}

	/**
	 * @param list<array{string, bool}> $findings
	 * @return list<string>
	 */
	private static function messages(array $findings): array
	{
		$messages = [];
		foreach ($findings as [$message]) {
			$messages[] = $message;
		}

		return $messages;
	}

	/**
	 * @return list<array{string, bool}> the message with its file, and whether it has a fix
	 */
	private function findings(): array
	{
		$output = $this->phpstan(['--error-format=json']);
		$start = strpos($output, '{"totals"');
		self::assertNotFalse($start, $output);
		$result = json_decode(substr($output, $start), true);
		self::assertIsArray($result, $output);
		self::assertSame([], $result['errors'] ?? null, $output);
		self::assertTrue(is_array($result['files'] ?? null));
		$findings = [];
		foreach ($result['files'] as $file => $fileResult) {
			self::assertIsString($file);
			self::assertTrue(is_array($fileResult) && is_array($fileResult['messages'] ?? null));
			foreach ($fileResult['messages'] as $message) {
				self::assertTrue(is_array($message) && is_string($message['message'] ?? null));
				$findings[] = [
					basename($file) . ': ' . $message['message'],
					($message['fixable'] ?? false) === true,
				];
			}
		}

		sort($findings);

		return $findings;
	}

	/**
	 * @param list<string> $options
	 */
	private function phpstan(array $options): string
	{
		$vendorDirectory = getenv('COMPOSER_VENDOR_DIR');
		$process = proc_open(
			[
				PHP_BINARY,
				self::Root . '/' . (is_string(
					$vendorDirectory,
				) && $vendorDirectory !== '' ? $vendorDirectory : 'vendor')
				. '/bin/phpstan',
				'analyse',
				'--no-progress',
				'-c',
				'phpstan.neon',
				...$options,
			],
			[1 => ['pipe', 'w'], 2 => ['file', $this->directory . '/errors.log', 'w']],
			$pipes,
			$this->directory,
		);
		self::assertTrue(is_resource($process));
		$output = (string) stream_get_contents($pipes[1]);
		fclose($pipes[1]);
		proc_close($process);
		$output .= file_get_contents($this->directory . '/errors.log');
		self::assertStringNotContainsString('Internal error', $output);

		return $output;
	}

}
