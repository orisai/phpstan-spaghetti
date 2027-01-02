<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Integration;

use function file_get_contents;
use function file_put_contents;
use function glob;
use function preg_replace;
use const DIRECTORY_SEPARATOR;

/**
 * The findings of a small project do not depend on the operating system and on the line endings of its files.
 *
 * @group windows
 */
final class PortabilityTest extends AnalysedDirectoryCase
{

	private const Findings = [
		'page.php:11:Dumped type: 1',
		'page.php:12:Variable $outside read after the include is defined only by included file lib/outside.php.',
		"page.php:13:Dumped type: 'outside'",
		'page.php:14:Included file parts/missing.php does not exist.',
		'page.php:15:Included file lib/opaque.php is outside the analysed paths: an include in lib/opaque.php cannot be'
			. ' resolved to a file, what it does is not followed.',
		'page.php:15:Included file lib/opaque.php reads $unknown, which might not be defined here.',
		'page.php:6:Included file src/parts/header.php reads $subtitle, which is not defined here.',
		'page.php:6:Variable $title of included file src/parts/header.php expects string, int given.',
		'page.php:6:Variable $unused of included file src/parts/header.php is not defined.',
		'page.php:7:Included file src/parts/footer.php reads $notPassed, which is not defined here.',
		'page.php:8:Variable $output read after the include is defined only by included file src/parts/outputs.php.',
		'parts/header.php:12:Variable $made declared as output by the file header expects string, int given at the end of'
			. ' the file, written here.',
		'parts/header.php:6:Variable $unused declared by the file header is never read by the file or the files it'
			. ' includes.',
	];

	/**
	 * @return iterable<string, array{string}>
	 */
	public static function provideLineEndings(): iterable
	{
		yield 'LF' => ["\n"];
		yield 'CRLF' => ["\r\n"];
	}

	/**
	 * @dataProvider provideLineEndings
	 */
	public function testFindings(string $lineEnding): void
	{
		$this->writeProject();
		$this->useLineEnding($lineEnding);

		$this->assertFindings(self::Findings);
	}

	public function testAnEditOfAnIncludedFileReachesItsIncluders(): void
	{
		$this->writeProject();
		$this->assertFindings(self::Findings);

		$this->write('src/parts/outputs.php', "\$output = 'text';\n");

		self::assertContains("page.php:11:Dumped type: 'text'", $this->findings([]));
	}

	public function testWindowsNames(): void
	{
		if (DIRECTORY_SEPARATOR !== '\\') {
			self::markTestSkipped('Only Windows takes backslashes and names in any case.');
		}

		$this->write('src/parts/part.php', "\$part = 1;\n");
		$this->write(
			'src/page.php',
			"include __DIR__ . '\\parts\\part.php';\n\\PHPStan\\dumpType(\$part);\n"
				. "include 'Parts\\PART.php';\n\\PHPStan\\dumpType(\$part);\n",
		);

		$this->assertFindings(['page.php:3:Dumped type: 1', 'page.php:5:Dumped type: 1']);
	}

	private function writeProject(): void
	{
		$this->write(
			'src/page.php',
			"/**\n * @var int \$id\n */\n\$title = 1;\n"
				. "include __DIR__ . '/parts/header.php';\n"
				. "include './parts/../parts/footer.php';\n"
				. "include 'parts/outputs.php';\n\n\n"
				. "\\PHPStan\\dumpType(\$output);\n"
				. "include __DIR__ . '/../lib/outside.php';\n"
				. "\\PHPStan\\dumpType(\$outside);\n"
				. "include __DIR__ . '/parts/missing.php';\n"
				. "include __DIR__ . '/../lib/opaque.php';\n"
				. "echo \$id;\n",
		);
		$this->write(
			'src/parts/header.php',
			"/**\n * @var string \$title\n * @var string\n *     \$subtitle\n * @var int \$unused\n"
				. " * @orisai-spaghetti-var-optional int \$level\n * @orisai-spaghetti-var-out string \$made\n"
				. " */\n\$level ??= 1;\necho \$title, \$subtitle, \$level;\n\$made = 1;\n",
		);
		$this->write('src/parts/footer.php', "echo \$notPassed;\n");
		$this->write('src/parts/outputs.php', "\$output = 1;\n");
		$this->write('lib/outside.php', "\$outside = 'outside';\n");
		$this->write('lib/opaque.php', "include \$unknown;\n");
	}

	private function useLineEnding(string $lineEnding): void
	{
		foreach (['/src/*.php', '/src/parts/*.php', '/lib/*.php'] as $pattern) {
			foreach ((array) glob($this->directory . $pattern) as $file) {
				file_put_contents(
					(string) $file,
					(string) preg_replace('~\n~', $lineEnding, (string) file_get_contents((string) $file)),
				);
			}
		}
	}

}
