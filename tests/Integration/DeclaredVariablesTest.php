<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Integration;

use function dirname;
use function file_put_contents;
use function is_dir;
use function mkdir;
use function sort;

/**
 * What a header declares is judged whether anything reads the variable or not: here only the header names it.
 */
final class DeclaredVariablesTest extends AnalysedDirectoryCase
{

	private const Output = "/** @orisai-spaghetti-var-out int \$x */\n";

	private const Text = "\$x = 'text';\n";

	private const Declared = 'Variable $x declared as output by the file header ';

	private const Throws = "if (rand(0, 1) === 1) {\n\tthrow new \\Exception();\n}\n";

	private const NotFollowed = ' is outside the analysed paths: what it does is not followed.';

	private const Unused = ' declared by the file header is never read by the file or the files it includes.';

	public function testAnOutputAnIncludedFileWrites(): void
	{
		$written = self::Declared . 'expects int, string given at the end of the file, written by included file src/';
		$this->assertCases([
			'plain' => [
				['a' => self::Output . self::include('b'), 'b' => self::Text],
				['a.php:3:' . $written . 'plain/b.php.'],
			],
			'nested' => [
				['a' => self::Output . self::include('m'), 'm' => self::include('b'), 'b' => self::Text],
				['a.php:3:' . $written . 'nested/b.php, through src/nested/m.php.'],
			],
			'conditional' => [
				[
					'a' => self::Output . "if (rand(0, 1) === 1) {\n\t" . self::include('b') . "}\n",
					'b' => "\$x = 1;\n",
				],
				['a.php:5:' . self::Declared . 'might not be defined at the end of the file.'],
			],
			'conditionalWrite' => [
				['a' => self::Output . self::include('b'), 'b' => "if (rand(0, 1) === 1) {\n\t\$x = 1;\n}\n"],
				['a.php:3:' . self::Declared . 'might not be defined at the end of the file.'],
			],
			'inFunction' => [
				[
					'page' => "function declaredInFunction(): void\n{\n\t" . self::include('a') . "}\n",
					'a' => self::Output . self::include('b'),
					'b' => self::Text,
				],
				['a.php:3:' . $written . 'inFunction/b.php.'],
			],
			'once' => [
				[
					'a' => self::Output . self::include('b', 'include_once') . self::include('b', 'include_once'),
					'b' => self::Text,
				],
				['a.php:3:' . $written . 'once/b.php.'],
			],
			'onceBefore' => [
				[
					'page' => self::include('b', 'include_once') . self::include('a'),
					'a' => self::Output . self::include('b', 'include_once'),
					'b' => "\$x = 1;\n",
				],
				[],
			],
			'argument' => [
				[
					'a' => self::Output . self::include('b'),
					'b' => "function declaredArgument(?string &\$to): void\n{\n\t\$to = 'text';\n}\n\n"
						. "declaredArgument(\$x);\n",
				],
				[
					'a.php:3:' . self::Declared . 'expects int, string|null given at the end of the file, '
					. 'written by included file src/argument/b.php.',
				],
			],
			'reference' => [
				['a' => self::Output . self::include('b'), 'b' => "\$y = 'text';\n\$x = &\$y;\n"],
				['a.php:3:' . $written . 'reference/b.php.'],
			],
			'never' => [
				['a' => self::Output . self::include('b'), 'b' => "\$y = 1;\n"],
				['a.php:3:' . self::Declared . 'is not defined at the end of the file.'],
			],
			'unset' => [
				[
					'a' => self::Output . self::include('b') . self::include('c'),
					'b' => "\$x = 1;\n",
					'c' => "unset(\$x);\n",
				],
				['a.php:4:' . self::Declared . 'is not defined at the end of the file.'],
			],
			'throws' => [
				['a' => self::Output . self::include('b') . self::Throws, 'b' => self::Text],
				[
					'a.php:3:' . self::Declared . 'expects int, string given when the file throws, '
					. 'written by included file src/throws/b.php.',
				],
			],
			'output' => [
				[
					'a' => self::Output . self::include('b'),
					'b' => "/** @orisai-spaghetti-var-out string \$x */\n" . self::Text,
				],
				['a.php:3:' . $written . 'output/b.php.'],
			],
		]);
	}

	public function testAnOutputTheIncluderPasses(): void
	{
		$this->assertCases([
			'passed' => [
				['page' => "\$x = 1;\n" . self::include('a'), 'a' => self::Output . "echo 1;\n"],
				[],
			],
			'passedText' => [
				['page' => self::Text . self::include('a'), 'a' => self::Output . "echo 1;\n"],
				['a.php:3:' . self::Declared . 'expects int, string given at the end of the file.'],
			],
			'passedByInclude' => [
				[
					'page' => self::include('b') . self::include('m'),
					'm' => self::include('a'),
					'a' => self::Output . "echo 1;\n",
					'b' => "\$x = 1;\n",
				],
				[],
			],
			'passedToThrow' => [
				['page' => "\$x = 1;\n" . self::include('a'), 'a' => self::Output . self::Throws . "\$x = 2;\n"],
				[],
			],
		]);
	}

	public function testAnOptionalInput(): void
	{
		$optional = "/** @orisai-spaghetti-var-optional int \$x */\necho 1;\n";
		$this->assertCases([
			'optional' => [
				['page' => self::include('b') . self::include('a'), 'a' => $optional, 'b' => self::Text],
				['a.php:2:Variable $x' . self::Unused, 'page.php:3:Variable $x of included file src/optional/a.php expects int, string given.'],
			],
			'optionalNested' => [
				['page' => self::Text . self::include('m'), 'm' => self::include('a'), 'a' => $optional],
				['a.php:2:Variable $x' . self::Unused, 'm.php:2:Variable $x of included file src/optionalNested/a.php expects int, string given.'],
			],
		]);
	}

	public function testAFileDescribedByItsHeader(): void
	{
		$this->write('lib/in.php', "/** @var int \$x */\necho 1;\n");
		$this->write('lib/out.php', "/** @orisai-spaghetti-var-out string \$x */\n" . self::Text);
		$in = "include __DIR__ . '/../../lib/in.php';\n";
		$out = "include __DIR__ . '/../../lib/out.php';\n";
		$this->assertCases([
			'input' => [
				['page' => self::include('b') . $in, 'b' => self::Text],
				[
					'page.php:3:Included file lib/in.php' . self::NotFollowed,
					'page.php:3:Variable $x of included file lib/in.php expects int, string given.',
				],
			],
			'inputNested' => [
				['page' => "\$x = 1;\n" . self::include('m'), 'm' => $in],
				['m.php:2:Included file lib/in.php' . self::NotFollowed],
			],
			'outputNested' => [
				['a' => self::Output . self::include('m'), 'm' => $out],
				[
					'a.php:3:' . self::Declared . 'expects int, string given at the end of the file, written by included file lib/out.php, '
					. 'through src/outputNested/m.php.',
					'm.php:2:Included file lib/out.php' . self::NotFollowed,
				],
			],
			'outputRead' => [
				['page' => self::include('m') . "\\PHPStan\\dumpType(\$x);\n", 'm' => $out],
				['m.php:2:Included file lib/out.php' . self::NotFollowed, 'page.php:3:Dumped type: string'],
			],
		]);
	}

	public function testAnOptionalInputOfAFileDescribedByItsHeader(): void
	{
		$optional = '@orisai-spaghetti-var-optional int $x';
		$this->write('lib/optional.php', '/** ' . $optional . " */\necho \$x ?? 1;\n");
		$this->write(
			'lib/both.php',
			"/**\n * " . $optional . "\n * @orisai-spaghetti-var-out string \$x\n */\n" . self::Text,
		);
		$include = "include __DIR__ . '/../../lib/optional.php';\n";
		$both = "include __DIR__ . '/../../lib/both.php';\n";
		$notFollowed = 'Included file lib/optional.php' . self::NotFollowed;
		$type = 'Variable $x of included file lib/optional.php expects int, string given.';
		$this->assertCases([
			'wrong' => [
				['page' => self::Text . $include],
				['page.php:3:' . $notFollowed, 'page.php:3:' . $type],
			],
			'right' => [
				['page' => "\$x = 1;\n" . $include],
				['page.php:3:' . $notFollowed],
			],
			'missing' => [
				['page' => $include],
				['page.php:2:' . $notFollowed],
			],
			'conditional' => [
				['page' => "if (rand(0, 1) === 1) {\n\t\$x = 1;\n}\n" . $include],
				['page.php:5:' . $notFollowed],
			],
			'inFunction' => [
				['page' => "function optionalInFunction(): void\n{\n\t" . self::Text . "\t" . $include . "}\n"],
				['page.php:5:' . $notFollowed, 'page.php:5:' . $type],
			],
			'nested' => [
				['page' => self::include('b') . self::include('m'), 'm' => $include, 'b' => self::Text],
				['m.php:2:' . $notFollowed, 'm.php:2:' . $type],
			],
			'alsoOutput' => [
				['page' => self::Text . $both . "\\PHPStan\\dumpType(\$x);\n"],
				[
					'page.php:3:Included file lib/both.php' . self::NotFollowed,
					'page.php:3:Variable $x of included file lib/both.php expects int, string given.',
					'page.php:4:Dumped type: string',
				],
			],
		]);
	}

	public function testAnEditOfTheHeaderOfAFileOutsideTheAnalysedPathsIsSeen(): void
	{
		$header = static fn (string $tag): string => '/** ' . $tag . " \$x */\necho 1;\n";
		$this->write('src/page.php', self::Text . "include __DIR__ . '/../lib/a.php';\n");
		$notFollowed = 'page.php:3:Included file lib/a.php' . self::NotFollowed;
		$type = 'page.php:3:Variable $x of included file lib/a.php expects int, string given.';

		$this->write('lib/a.php', $header('@orisai-spaghetti-var-optional string'));
		self::assertSame([$notFollowed], $this->findings([]));

		$this->write('lib/a.php', $header('@orisai-spaghetti-var-optional int'));
		self::assertSame([$notFollowed, $type], $this->findings([]));

		$this->write('src/page.php', "include __DIR__ . '/../lib/a.php';\n");
		self::assertSame(['page.php:2:Included file lib/a.php' . self::NotFollowed], $this->findings([]));

		$this->write('lib/a.php', $header('@var int'));
		self::assertSame(
			[
				'page.php:2:Included file lib/a.php' . self::NotFollowed,
				'page.php:2:Variable $x of included file lib/a.php is not defined.',
			],
			$this->findings([]),
		);
	}

	public function testAnOutputAFunctionDefinesAsAGlobal(): void
	{
		$binds = "global \$x;\n\t\$x = 1;\n";
		$this->write(
			'src/declared.php',
			"function globalDeep(): void\n{\n\tglobalNamed();\n}\n\nfunction globalNamed(): void\n{\n\t" . $binds . "}\n\n"
			. "function globalArray(): void\n{\n\t\$GLOBALS['x'] = 1;\n}\n\n"
			. "function globalByName(string \$name): void\n{\n\tglobal \$\$name;\n\t\$\$name = 1;\n}\n\n"
			. "function globalOther(): int\n{\n\tglobal \$y;\n\n\treturn \$GLOBALS['x'] ?? 1;\n}\n\n"
			. "class GlobalSetter\n{\n\n\tpublic function set(): void\n\t{\n\t\tglobal \$x;\n\t\t\$x = 1;\n\t}\n\n"
			. "\tpublic static function deep(): void\n\t{\n\t\t(new self())->set();\n\t\tself::other();\n\t}\n\n"
			. "\tprivate static function other(): void\n\t{\n\t\tglobalNamed();\n\t}\n\n}\n",
		);
		$possibly = ':' . self::Declared . 'might not be defined at the end of the file.';
		$certain = ':' . self::Declared . 'is not defined at the end of the file.';
		$this->assertCases([
			'own' => [
				['a' => self::Output . "function globalOwn(): void\n{\n\t" . $binds . "}\n\nglobalOwn();\n"],
				['a.php:9' . $possibly],
			],
			'ownNotCalled' => [
				['a' => self::Output . "function globalNotCalled(): void\n{\n\t" . $binds . "}\n\necho 1;\n"],
				['a.php:9' . $certain],
			],
			'deep' => [['a' => self::Output . "globalDeep();\n"], ['a.php:3' . $possibly]],
			'array' => [['a' => self::Output . "globalArray();\n"], ['a.php:3' . $possibly]],
			'byName' => [['a' => self::Output . "globalByName('x');\n"], ['a.php:3' . $possibly]],
			'other' => [['a' => self::Output . "globalOther();\n"], ['a.php:3' . $certain]],
			'closure' => [
				['a' => self::Output . "(function (): void {\n\t" . $binds . "})();\n"],
				['a.php:6' . $possibly],
			],
			'method' => [
				['a' => self::Output . "\$setter = new \\GlobalSetter();\n\$setter->set();\n"],
				['a.php:4' . $possibly],
			],
			'static' => [['a' => self::Output . "\\GlobalSetter::deep();\n"], ['a.php:3' . $possibly]],
			'inIncluded' => [
				['a' => self::Output . self::include('m'), 'm' => self::include('b'), 'b' => "globalNamed();\n"],
				['a.php:3' . $possibly],
			],
			'inFunction' => [
				[
					'page' => "function globalIncluder(): void\n{\n\t" . self::include('a') . "}\n",
					'a' => self::Output . "globalNamed();\n",
				],
				['a.php:3' . $certain],
			],
			'afterReturn' => [
				['a' => self::Output . "if (rand(0, 1) === 1) {\n\treturn;\n}\n\nglobalNamed();\n"],
				['a.php:4:' . self::Declared . 'is not defined when the file returns.', 'a.php:7' . $possibly],
			],
			'assignedAfter' => [['a' => self::Output . "globalNamed();\n\$x = 1;\n"], []],
			'wrongType' => [
				['a' => self::Output . "globalNamed();\n" . self::Text],
				['a.php:4:' . self::Declared . 'expects int, string given at the end of the file, written here.'],
			],
		]);
	}

	public function testAnEditOfAFunctionDefiningAnOutputAsAGlobalIsSeen(): void
	{
		$function = static fn (string $body): string => "function globalEdited(): void\n{\n\t" . $body . "\n}\n";
		$this->write('src/page.php', self::include('a'));
		$this->write('src/a.php', self::Output . self::include('b'));
		$this->write('src/b.php', "globalEdited();\n");
		$output = 'a.php:3:' . self::Declared;

		$this->write('src/functions.php', $function("global \$y;\n\t\$y = 1;"));
		self::assertSame([$output . 'is not defined at the end of the file.'], $this->findings([]));

		$this->write('src/functions.php', $function("global \$x;\n\t\$x = 1;"));
		self::assertSame([$output . 'might not be defined at the end of the file.'], $this->findings([]));

		$this->write('src/b.php', "echo 1;\n");
		self::assertSame([$output . 'is not defined at the end of the file.'], $this->findings([]));

		$this->write('src/b.php', "globalEdited();\n");
		self::assertSame([$output . 'might not be defined at the end of the file.'], $this->findings([]));
	}

	public function testAnEditOfTheIncludedFileIsSeen(): void
	{
		$this->write('src/page.php', self::include('a'));
		$this->write('src/a.php', self::Output . self::include('m'));
		$this->write('src/m.php', self::include('b'));
		$output = 'a.php:3:' . self::Declared;

		$this->write('src/b.php', "\$x = 1;\n");
		self::assertSame([], $this->findings([]));

		$this->write('src/b.php', self::Text);
		self::assertSame(
			[$output . 'expects int, string given at the end of the file, written by included file src/b.php, through src/m.php.'],
			$this->findings([]),
		);

		$this->write('src/b.php', "\$y = 1;\n");
		self::assertSame([$output . 'is not defined at the end of the file.'], $this->findings([]));
	}

	/**
	 * @param array<string, array{array<string, string>, list<string>}> $cases by directory, the files (without a page,
	 *     one including `a`) and the findings
	 */
	private function assertCases(array $cases): void
	{
		$expected = [];
		foreach ($cases as $directory => [$files, $findings]) {
			foreach ($files + ['page' => self::include('a')] as $file => $code) {
				$this->write('src/' . $directory . '/' . $file . '.php', $code);
			}

			foreach ($findings as $finding) {
				$expected[] = $directory . '/' . $finding;
			}
		}

		sort($expected);
		$this->assertFindings($expected);
	}

	private function write(string $file, string $code): void
	{
		$path = $this->directory . '/' . $file;
		if (!is_dir(dirname($path))) {
			mkdir(dirname($path), 0777, true);
		}

		file_put_contents($path, "<?php\n" . $code);
	}

	private static function include(string $file, string $construct = 'include'): string
	{
		return $construct . " __DIR__ . '/" . $file . ".php';\n";
	}

}
