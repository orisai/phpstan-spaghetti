<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Integration;

/**
 * An include path of a constant a file outside the analysed paths defines.
 */
final class OutsideConstantTest extends AnalysedDirectoryCase
{

	private const Input = "/** @var int \$x */\necho \$x;\n";

	private const Include = "include __DIR__ . '/../lib/paths.php';\n";

	private const Found = 'page.php:4:Variable $x of included file src/a.php expects int, string given.';

	private const Unknown = 'page.php:4:Path of the included file cannot be resolved to specific files.';

	private const Page = self::Include . "\$x = 'text';\ninclude Target;\n";

	protected function setUp(): void
	{
		parent::setUp();
		$this->write('src/a.php', self::Input);
		$this->write('src/b.php', "echo 1;\n");
		$this->write('src/page.php', self::Page);
	}

	public function testAnIncludedFileDefinesTheConstantAndAnEditOfItIsSeen(): void
	{
		$this->write('lib/paths.php', "const Target = __DIR__ . '/../src/a.php';\n");
		$this->assertFindings([self::Found]);

		$this->write('lib/paths.php', "const Target = __DIR__ . '/../src/b.php';\n");
		self::assertSame([], $this->findings([]));

		$this->write('lib/paths.php', "echo 1;\n");
		self::assertSame([self::Unknown], $this->findings([]));

		$this->write('lib/paths.php', "define('Target', dirname(__DIR__) . '/src/a.php');\n");
		self::assertSame([self::Found], $this->findings([]));
	}

	public function testAConstantMayNameTheFileDefiningTheNext(): void
	{
		$this->write('lib/paths.php', "const Lib = __DIR__ . '/';\ninclude Lib . 'more.php';\n");
		$this->write('lib/more.php', "define('Target', Lib . '../src/a.php');\n");
		$this->assertFindings([self::Found]);
	}

	public function testTheDefinitionOfAnAnalysedFileIsTaken(): void
	{
		$this->write('lib/paths.php', "define('Target', \$_GET['a']);\n");
		$this->write('src/paths.php', "const Target = __DIR__ . '/a.php';\ninclude Target;\n");
		$this->assertFindings([
			self::Found,
			'paths.php:3:Variable $x of included file src/a.php is not defined.',
		]);
	}

	public function testAFileNoIncludeRunsDefinesNothing(): void
	{
		$this->write('lib/paths.php', "echo 1;\n");
		$this->write('lib/other.php', "const Target = __DIR__ . '/../src/a.php';\n");
		$this->assertFindings([self::Unknown]);
	}

}
