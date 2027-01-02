<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Integration;

use Composer\Autoload\ClassLoader;
use function mkdir;
use function sprintf;
use function var_export;

/**
 * `@internal` of a file: only files of its own package should include it.
 */
final class InternalFileTest extends AnalysedDirectoryCase
{

	private const Finding = 'Included file vendor/%s/a.php is internal to package %1$s.';

	protected string $identifiers = 'orisai\.spaghetti\.includedFileInternal|orisai\.spaghetti\.headerWriteUndeclared';

	protected function setUp(): void
	{
		parent::setUp();
		$versions = [];
		foreach (['acme/one' => 'vendor/acme/one', 'acme/two' => 'src/two'] as $package => $directory) {
			mkdir($this->directory . '/' . $directory, 0777, true);
			$versions[$package] = ['install_path' => $this->directory . '/' . $directory, 'dev_requirement' => false];
		}

		$this->write('vendor/composer/installed.php', 'return ' . var_export([
			'root' => ['name' => 'acme/root', 'install_path' => $this->directory],
			'versions' => $versions,
		], true) . ";\n");
		// PHPStan loads it from its working directory.
		$this->write('vendor/autoload.php', sprintf(
			"\$loader = new \\%s(%s);\n\$loader->register();\n\nreturn \$loader;\n",
			ClassLoader::class,
			var_export($this->directory . '/vendor', true),
		));
	}

	public function testAFileOfAnotherPackageOutsideTheAnalysedPaths(): void
	{
		$this->write('vendor/acme/one/a.php', "/** @internal */\n\necho 1;\n");
		$this->write('vendor/acme/one/b.php', "/** @internal */\n\n/** @var int \$b */\necho \$b;\n");
		$this->write('vendor/acme/one/public.php', "include __DIR__ . '/a.php';\n");
		$this->write('vendor/acme/one/mention.php', "/** Not @internal. */\n\necho 1;\n");
		$this->write(
			'vendor/acme/one/declares.php',
			"/** @internal */\nfunction a(): void\n{\n}\n",
		);
		$this->write(
			'src/page.php',
			"\$b = 1;\n" . self::vendor('one/a') . self::vendor('one/b') . self::vendor('one/public')
				. self::vendor('one/mention') . self::vendor('one/declares'),
		);
		$this->assertFindings([
			'page.php:3:' . sprintf(self::Finding, 'acme/one'),
			'page.php:4:Included file vendor/acme/one/b.php is internal to package acme/one.',
		]);
	}

	public function testAnAnalysedFile(): void
	{
		$internal = "/** @internal */\n\necho 1;\n";
		$this->write('vendor/acme/one/a.php', $internal);
		$this->write('src/a.php', $internal);
		$this->write('src/two/b.php', $internal);
		$this->write('src/two/own.php', "include __DIR__ . '/b.php';\n");
		$this->write(
			'src/two/other.php',
			"include __DIR__ . '/../../vendor/acme/one/a.php';\ninclude __DIR__ . '/../a.php';\n",
		);
		$this->write('src/page.php', "include __DIR__ . '/a.php';\ninclude __DIR__ . '/two/b.php';\n");
		$this->assertFindings([
			'page.php:3:Included file src/two/b.php is internal to package acme/two.',
			'two/other.php:2:' . sprintf(self::Finding, 'acme/one'),
			'two/other.php:3:Included file src/a.php is internal to the project.',
		]);
	}

	public function testWhereTheTagMarksTheFile(): void
	{
		$this->openProject();
		$write = 'a.php:%d:File may overwrite variable $i of its includer, which its header does not declare.';
		$header = "/** @var int \$a */\n\$i = \$a;\n";
		$this->assertCases([
			'own_doc' => [['a' => "/** @internal */\n\n" . $header], []],
			'before_declare' => [['a' => "/** @internal */\ndeclare(strict_types = 1);\n\n" . $header], []],
			'in_a_namespace' => [['a' => "namespace Acme;\n\n/** @internal */\n\n" . $header], []],
			'after_an_import' => [['a' => "use ArrayObject;\n\n/** @internal */\n\n" . $header], []],
			'block_comment' => [['a' => "/* @internal */\n\n" . $header], [sprintf($write, 4)]],
			'psalm' => [['a' => "/** @psalm-internal Acme */\n\n" . $header], [sprintf($write, 4)]],
			'later' => [['a' => $header . "\n/** @internal */\necho 1;\n"], [sprintf($write, 2)]],
		]);
	}

	public function testAnEditOfTheTagIsSeen(): void
	{
		$this->write('vendor/acme/one/a.php', "echo 1;\n");
		$this->write('src/page.php', self::vendor('one/a'));
		$this->assertFindings([]);
		$this->write('vendor/acme/one/a.php', "/** @internal */\n\necho 1;\n");
		$this->assertFindings(['page.php:2:' . sprintf(self::Finding, 'acme/one')]);
	}

	private static function vendor(string $file): string
	{
		return "include __DIR__ . '/../vendor/acme/" . $file . ".php';\n";
	}

}
