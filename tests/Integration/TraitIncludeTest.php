<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Integration;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\OriPhpstan\Spaghetti\Toolkit\TempDirectory;
use function fclose;
use function file_put_contents;
use function getenv;
use function is_array;
use function is_dir;
use function is_resource;
use function is_string;
use function json_decode;
use function mkdir;
use function proc_close;
use function proc_open;
use function rmdir;
use function sort;
use function str_replace;
use function stream_get_contents;
use function strpos;
use function strtr;
use function substr;
use function unlink;
use const PHP_BINARY;

/**
 * An include in a trait method is a site of the trait's file, whichever class uses the trait; its findings are reported
 * once per using class, as PHPStan reports the other errors of a trait's body.
 */
final class TraitIncludeTest extends TestCase
{

	private const Root = __DIR__ . '/../..';

	private const Body = "\t\t\$title = 5;\n\t\tinclude __DIR__ . '/../parts/defines.php';\n\t\techo \$defined;\n"
		. "\t\tinclude __DIR__ . '/../parts/header.php';\n\t\tinclude 'sibling.php';\n\t\techo \$near;\n";

	private string $directory;

	protected function setUp(): void
	{
		$this->directory = TempDirectory::inProject('trait-include');
		@mkdir($this->directory . '/src/lib', 0777, true);
		@mkdir($this->directory . '/src/parts', 0777, true);
		@mkdir($this->directory . '/src/users', 0777, true);
		file_put_contents(
			$this->directory . '/phpstan.neon',
			"includes:\n\t- " . self::Root . "/extension.neon\n\nparameters:\n\tlevel: max\n\ttmpDir: tmp\n\tpaths:\n\t\t- src\n",
		);
		file_put_contents($this->directory . '/src/parts/defines.php', "<?php\n\$defined = 'a';\n");
		file_put_contents(
			$this->directory . '/src/parts/header.php',
			"<?php\n/**\n * @var string \$title\n */\necho \$title;\n",
		);
		file_put_contents($this->directory . '/src/lib/sibling.php', "<?php\n\$near = 'b';\n");
		file_put_contents(
			$this->directory . '/src/lib/function.php',
			"<?php\nfunction show(): void\n{\n" . self::Body . "}\n",
		);
		file_put_contents(
			$this->directory . '/src/lib/Method.php',
			"<?php\nfinal class Method\n{\n\tpublic function show(): void\n\t{\n" . self::Body . "\t}\n}\n",
		);
		$this->writeTrait(self::Body);
		foreach (['First', 'Second'] as $class) {
			file_put_contents(
				$this->directory . '/src/users/' . $class . '.php',
				"<?php\nfinal class $class\n{\n\tuse Including;\n}\n",
			);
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

	public function testAnIncludeInATraitMethodIsReportedInTheTraitsFileForEachUsingClass(): void
	{
		$expected = [
			...$this->findings('Including.php (in context of class First)', 6),
			...$this->findings('Including.php (in context of class Second)', 6),
			...$this->findings('Method.php', 6),
			...$this->findings('function.php', 4),
		];
		sort($expected);
		self::assertSame($expected, $this->messages());
	}

	public function testAnEditedTraitFileIsAnalysedAgainInEveryUsingClass(): void
	{
		$this->messages();
		$this->writeTrait(
			str_replace("\t\techo \$defined;\n", "\t\t\$defined = 1;\n\t\techo \$defined;\n", self::Body),
		);

		$expected = [];
		foreach (['Including.php (in context of class First)', 'Including.php (in context of class Second)'] as $file) {
			foreach ($this->findings($file, 6) as $finding) {
				if (strpos($finding, '$defined') === false) {
					$expected[] = strtr($finding, [':9 ' => ':10 ', ':10 ' => ':11 ']);
				}
			}
		}

		$expected = [...$expected, ...$this->findings('Method.php', 6), ...$this->findings('function.php', 4)];
		sort($expected);
		self::assertSame($expected, $this->messages());
	}

	/**
	 * @return list<string> the findings of a copy of the body whose first line is the line
	 */
	private function findings(string $file, int $line): array
	{
		return [
			"lib/$file:" . ($line + 1) . ' orisai.spaghetti.variableDefinedByInclude Variable $defined read after the include'
				. ' is defined only by included file src/parts/defines.php.',
			"lib/$file:" . ($line + 3) . ' orisai.spaghetti.includedVariableType Variable $title of included file'
				. ' src/parts/header.php expects string, int given.',
			"lib/$file:" . ($line + 4) . ' orisai.spaghetti.variableDefinedByInclude Variable $near read after the include'
				. ' is defined only by included file src/lib/sibling.php.',
		];
	}

	private function writeTrait(string $body): void
	{
		file_put_contents(
			$this->directory . '/src/lib/Including.php',
			"<?php\ntrait Including\n{\n\tpublic function show(): void\n\t{\n" . $body . "\t}\n}\n",
		);
	}

	/**
	 * @return list<string>
	 */
	private function messages(): array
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
				'--error-format=json',
				'-c',
				'phpstan.neon',
			],
			[1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
			$pipes,
			$this->directory,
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
		self::assertSame([], $result['errors'] ?? null, $output);
		$files = $result['files'] ?? null;
		self::assertTrue(is_array($files));

		$messages = [];
		foreach ($files as $file => $fileResult) {
			self::assertIsString($file);
			self::assertIsArray($fileResult);
			$fileMessages = $fileResult['messages'] ?? [];
			self::assertIsArray($fileMessages);
			foreach ($fileMessages as $message) {
				self::assertIsArray($message);
				$line = $message['line'] ?? 0;
				$identifier = $message['identifier'] ?? '';
				$text = $message['message'] ?? '';
				self::assertIsInt($line);
				self::assertIsString($identifier);
				self::assertIsString($text);
				$messages[] = substr(
					$file,
					(int) strpos($file, '/src/') + 5,
				) . ':' . $line . ' ' . $identifier . ' ' . $text;
			}
		}

		sort($messages);

		return $messages;
	}

}
