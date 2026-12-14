<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Integration;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\OriPhpstan\Spaghetti\Toolkit\TempDirectory;
use function array_filter;
use function array_keys;
use function array_map;
use function array_values;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function implode;
use function is_array;
use function is_dir;
use function is_resource;
use function is_string;
use function json_decode;
use function mkdir;
use function proc_close;
use function proc_open;
use function realpath;
use function rmdir;
use function serialize;
use function sort;
use function str_replace;
use function stream_get_contents;
use function strlen;
use function substr;
use function unlink;
use function unserialize;
use function var_export;
use const PHP_BINARY;

/**
 * The summaries are rebuilt exactly when something that can change them changes, and a warm build then gives what a
 * cold one does.
 */
final class SummaryInvalidationTest extends TestCase
{

	private string $directory;

	protected function setUp(): void
	{
		$this->directory = TempDirectory::inProject('invalidation');
		@mkdir($this->directory . '/scripts', 0777, true);
		@mkdir($this->directory . '/lib', 0777, true);
		@mkdir($this->directory . '/ext', 0777, true);
		$this->directory = (string) realpath($this->directory);
		file_put_contents(
			$this->directory . '/scripts/page.php',
			"<?php\n\$made = Lib::make();\n\$tagged = Lib::tag();\ninclude __DIR__ . '/part.php';\necho \$maybe ?? '';\n",
		);
		file_put_contents(
			$this->directory . '/scripts/part.php',
			"<?php\n\$copy = \$made;\n\$tag = \$tagged;\nif (rand()) {\n\t\$maybe = 1;\n\tstop();\n}\n",
		);
		$this->writeLib('int', '1');
		file_put_contents($this->directory . '/lib/functions.php', "<?php\nfunction stop(): void\n{\n}\n");
		$this->writeExtension("'tag'");
		file_put_contents(
			$this->directory . '/project.neon',
			"parameters:\n\tscanDirectories:\n\t\t- " . $this->directory . "/lib\n\tbootstrapFiles:\n\t\t- "
			. $this->directory . "/lib/functions.php\n",
		);
		$this->writeServices('tag');
		$this->writeBaseline([]);
		$this->writeReporting('false', []);
		file_put_contents($this->directory . '/inference.neon', "parameters:\n\tearlyTerminatingFunctionCalls: []\n");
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

	public function testABaselineEntryBuildsNothing(): void
	{
		$this->build();
		$files = $this->cacheFiles();

		$this->writeBaseline(['#^Variable \$copy might not be defined\.$#']);
		self::assertSame(0, $this->build()['builds']);
		self::assertSame($files, $this->cacheFiles());
	}

	public function testIgnoredErrorsAndReportingParametersBuildNothing(): void
	{
		$this->build();
		$files = $this->cacheFiles();

		$this->writeReporting('true', ['#^Unused#']);
		self::assertSame(0, $this->build()['builds']);
		self::assertSame($files, $this->cacheFiles());

		file_put_contents($this->directory . '/more.neon', "parameters:\n\tignoreErrors:\n\t\t- '#^More$#'\n");
		self::assertSame(0, $this->build(['--include=' . $this->directory . '/more.neon'])['builds']);
		self::assertSame($files, $this->cacheFiles());
	}

	public function testAnUnrelatedPackageBuildsNothing(): void
	{
		$this->build(['--package=acme/unrelated@1']);
		$files = $this->cacheFiles();

		self::assertSame(0, $this->build(['--package=acme/unrelated@2'])['builds']);
		self::assertSame(0, $this->build([])['builds']);
		self::assertSame($files, $this->cacheFiles());
	}

	public function testAnInternalFunctionNamedOutsideTheScriptsWalksNothing(): void
	{
		file_put_contents($this->directory . '/scripts/Helper.php', "<?php\nfinal class Helper\n{\n}\n");
		$before = $this->build();

		file_put_contents(
			$this->directory . '/scripts/Helper.php',
			"<?php\nfinal class Helper\n{\n\tpublic function last(): void\n\t{\n\t\tarray_key_last([1]);\n\t}\n}\n",
		);
		$after = $this->build();
		self::assertSame(1, $after['builds']);
		self::assertSame(0, $after['statistics']['walks']);
		self::assertSame($before['summaries'], $after['summaries']);
	}

	public function testAClassAScriptUsesRebuilds(): void
	{
		$before = $this->build();
		$this->writeLib('string', "'a'");
		$this->assertRebuiltAsCold($before);
	}

	public function testAnInferenceParameterRebuilds(): void
	{
		$before = $this->build();
		file_put_contents(
			$this->directory . '/inference.neon',
			"parameters:\n\tearlyTerminatingFunctionCalls: [stop]\n",
		);
		$this->assertRebuiltAsCold($before);
	}

	public function testAnExtensionRebuilds(): void
	{
		$before = $this->build();
		$this->writeExtension("'tag' . '!'");
		$before = $this->assertRebuiltAsCold($before);

		$this->writeServices('other');
		$this->assertRebuiltAsCold($before);
	}

	public function testAChangedVersionOfAPackageAScriptUsesWalksTheScriptAgain(): void
	{
		file_put_contents(
			$this->directory . '/scripts/vendor.php',
			"<?php\n\$trimmed = \\Nette\\Utils\\Strings::trim(' a ');\ninclude __DIR__ . '/shown.php';\n",
		);
		file_put_contents($this->directory . '/scripts/shown.php', "<?php\necho \$trimmed;\n");
		$before = $this->build(['--composer']);
		self::assertSame(4, $before['statistics']['walks']);
		self::assertSame(0, $this->build(['--composer'])['builds']);
		$recorded = $this->recordedPackages();
		self::assertCount(2, $recorded);
		foreach ($recorded as $packages) {
			self::assertSame(['nette/utils'], array_keys($packages));
			self::assertNotSame('', $packages['nette/utils']);
		}

		$this->recordPackageVersion('nette/utils', 'stale');
		$after = $this->build(['--composer']);
		self::assertSame(1, $after['builds']);
		self::assertSame(1, $after['statistics']['walks']);
		self::assertSame(3, $after['statistics']['cacheHits']);
		self::assertSame($before['summaries'], $after['summaries']);
		self::assertSame($recorded, $this->recordedPackages());
	}

	public function testThePackageOfAnExtensionRebuilds(): void
	{
		$extension = '--package=acme/extension@1@' . $this->directory . '/ext';
		$before = $this->build([$extension]);
		self::assertSame(0, $this->build([$extension])['builds']);

		$after = $this->build(['--package=acme/extension@2@' . $this->directory . '/ext']);
		self::assertSame(1, $after['builds']);
		self::assertGreaterThan(0, $after['statistics']['walks']);
		self::assertSame($before['summaries'], $after['summaries']);
	}

	/**
	 * @param array{summaries: string, builds: int, statistics: array{walks: int, cacheHits: int}} $before
	 * @return array{summaries: string, builds: int, statistics: array{walks: int, cacheHits: int}}
	 */
	private function assertRebuiltAsCold(array $before): array
	{
		$warm = $this->build();
		self::assertSame(1, $warm['builds']);
		self::assertGreaterThan(0, $warm['statistics']['walks']);
		self::assertNotSame($before['summaries'], $warm['summaries']);
		self::assertSame($this->build([], 'cold-' . $warm['summaries'])['summaries'], $warm['summaries']);
		self::assertSame(0, $this->build()['builds']);

		return $warm;
	}

	private function writeLib(string $type, string $value): void
	{
		file_put_contents(
			$this->directory . '/lib/Lib.php',
			"<?php\nclass Lib\n{\n\tpublic static function make(): $type\n\t{\n\t\treturn $value;\n\t}\n\n"
			. "\tpublic static function tag(): string\n\t{\n\t\treturn '';\n\t}\n}\n",
		);
	}

	private function writeExtension(string $value): void
	{
		file_put_contents(
			$this->directory . '/ext/TagExtension.php',
			<<<PHP
			<?php
			use PhpParser\\Node\\Expr\\StaticCall;
			use PHPStan\\Analyser\\Scope;
			use PHPStan\\Reflection\\MethodReflection;
			use PHPStan\\Type\\Constant\\ConstantStringType;
			use PHPStan\\Type\\DynamicStaticMethodReturnTypeExtension;
			use PHPStan\\Type\\Type;

			final class TagExtension implements DynamicStaticMethodReturnTypeExtension
			{
				private string \$prefix;

				public function __construct(string \$prefix)
				{
					\$this->prefix = \$prefix;
				}

				public function getClass(): string
				{
					return 'Lib';
				}

				public function isStaticMethodSupported(MethodReflection \$methodReflection): bool
				{
					return \$methodReflection->getName() === 'tag';
				}

				public function getTypeFromStaticMethodCall(MethodReflection \$methodReflection, StaticCall \$methodCall, Scope \$scope): ?Type
				{
					return new ConstantStringType(\$this->prefix . $value);
				}
			}

			PHP,
		);
	}

	private function writeServices(string $prefix): void
	{
		file_put_contents(
			$this->directory . '/services.neon',
			"services:\n\t-\n\t\tclass: TagExtension\n\t\targuments:\n\t\t\tprefix: $prefix\n\t\ttags:\n"
			. "\t\t\t- phpstan.broker.dynamicStaticMethodReturnTypeExtension\n",
		);
	}

	/**
	 * @param list<string> $messages
	 */
	private function writeBaseline(array $messages): void
	{
		$entries = '';
		foreach ($messages as $message) {
			$entries .= "\t['message' => " . var_export(
				$message,
				true,
			) . ", 'path' => __DIR__ . '/scripts/part.php'],\n";
		}

		file_put_contents(
			$this->directory . '/baseline.php',
			"<?php declare(strict_types = 1);\n\n\$ignoreErrors = [\n$entries];\n\n"
			. "return ['parameters' => ['ignoreErrors' => \$ignoreErrors]];\n",
		);
	}

	/**
	 * @param list<string> $ignored
	 */
	private function writeReporting(string $maybes, array $ignored): void
	{
		file_put_contents(
			$this->directory . '/reporting.neon',
			"parameters:\n\treportMaybesInMethodSignatures: $maybes\n\treportUnmatchedIgnoredErrors: $maybes\n"
			. "\terrorFormat: " . ($maybes === 'true' ? 'json' : 'table') . "\n\ttips:\n\t\ttreatPhpDocTypesAsCertain: $maybes\n"
			. "\tignoreErrors:\n" . implode(
				'',
				array_map(static fn (string $message): string => "\t\t- '$message'\n", $ignored),
			)
			. ($ignored === [] ? "\t\t- '#^never matched$#'\n" : ''),
		);
	}

	/**
	 * @return list<string>
	 */
	private function cacheFiles(): array
	{
		$directory = $this->directory . '/tmp/orisai-spaghetti';
		$files = [];
		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS),
		);
		foreach ($iterator as $file) {
			if ($file instanceof SplFileInfo) {
				$files[] = substr($file->getPathname(), strlen($directory) + 1);
			}
		}

		sort($files);

		return $files;
	}

	/**
	 * @return array<string, array<string, string>> the packages and versions each cache file records, by the file
	 */
	private function recordedPackages(): array
	{
		$recorded = [];
		foreach ($this->serializedCacheFiles() as $file) {
			$data = unserialize(
				(string) file_get_contents($this->directory . '/tmp/orisai-spaghetti/' . $file),
				['allowed_classes' => false],
			);
			$packages = self::packagesIn($data);
			if ($packages !== []) {
				$recorded[$file] = $packages;
			}
		}

		return $recorded;
	}

	private function recordPackageVersion(string $package, string $version): void
	{
		foreach ($this->serializedCacheFiles() as $file) {
			$path = $this->directory . '/tmp/orisai-spaghetti/' . $file;
			$data = unserialize((string) file_get_contents($path), ['allowed_classes' => false]);
			$changed = self::withPackageVersion($data, $package, $version);
			if ($changed !== $data) {
				file_put_contents($path, serialize($changed));
			}
		}
	}

	/**
	 * @return list<string>
	 */
	private function serializedCacheFiles(): array
	{
		return array_values(array_filter(
			$this->cacheFiles(),
			static fn (string $file): bool => substr($file, -4) === '.ser',
		));
	}

	/**
	 * @param mixed $data
	 * @return array<string, string>
	 */
	private static function packagesIn($data): array
	{
		if (!is_array($data)) {
			return [];
		}

		$found = [];
		foreach ($data as $key => $value) {
			if ($key === 'packages' && is_array($value)) {
				foreach ($value as $package => $version) {
					$found[(string) $package] = is_string($version) ? $version : '';
				}
			} else {
				$found += self::packagesIn($value);
			}
		}

		return $found;
	}

	/**
	 * @param mixed $data
	 * @return mixed
	 */
	private static function withPackageVersion($data, string $package, string $version)
	{
		if (!is_array($data)) {
			return $data;
		}

		foreach ($data as $key => $value) {
			if ($key === 'packages' && is_array($value) && isset($value[$package])) {
				$value[$package] = $version;
				$data[$key] = $value;
			} else {
				$data[$key] = self::withPackageVersion($value, $package, $version);
			}
		}

		return $data;
	}

	/**
	 * @param list<string> $options
	 * @return array{summaries: string, builds: int, statistics: array{walks: int, cacheHits: int}}
	 */
	private function build(array $options = [], string $tmp = 'tmp'): array
	{
		$process = proc_open(
			[
				PHP_BINARY,
				__DIR__ . '/build-summaries.php',
				$this->directory . '/' . $tmp,
				'1',
				'--require=' . $this->directory . '/ext/TagExtension.php',
				'--include=' . $this->directory . '/project.neon',
				'--include=' . $this->directory . '/services.neon',
				'--include=' . $this->directory . '/baseline.php',
				'--include=' . $this->directory . '/reporting.neon',
				'--include=' . $this->directory . '/inference.neon',
				...$options,
				$this->directory . '/scripts',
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

		/** @var array{summaries: string, builds: int, statistics: array{walks: int, cacheHits: int}} $result */
		$result = json_decode(str_replace("\r", '', $output), true);

		return $result;
	}

}
