<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Integration;

use function file_get_contents;
use function file_put_contents;
use function preg_replace;
use function sort;
use function str_replace;
use function strpos;

/**
 * `@throws` and `@return` of a file header: applied at the include, judged in the file as PHPStan judges a function.
 */
final class HeaderThrowsTest extends AnalysedDirectoryCase
{

	private const Exceptions = "\texceptions:\n";

	private const Missing = "\t\tcheck:\n\t\t\tmissingCheckedExceptionInThrows: true\n";

	/** Per case the tag and the code of the file and of the function. */
	private const Bodies = [
		'thrown' => ['RuntimeException', 'if ($a === 1) { throw new RuntimeException(); }'],
		'thrown in part' => [
			'RuntimeException|LogicException',
			'if ($a === 1) { throw new RuntimeException(); } if ($a === 2) { throw new JsonException(); }',
		],
		'a subclass thrown' => ['LogicException', 'if ($a === 1) { throw new DomainException(); }'],
		'a subclass declared' => ['DomainException', 'if ($a === 1) { throw new LogicException(); }'],
		'void' => ['void', 'if ($a === 1) { throw new RuntimeException(); } if ($a === 2) { throw new Error(); }'],
		'nothing declared' => [null, 'if ($a === 1) { throw new RuntimeException(); } if ($a === 2) { throw new Error(); }'],
		'caught' => ['RuntimeException', 'try { throw new RuntimeException(); } catch (RuntimeException $e) { }'],
		'of a call' => ['RuntimeException', 'declares(); unknown();'],
		'of a call declaring something else' => ['LogicException', 'declares();'],
		'of a call declaring nothing' => ['RuntimeException', 'silent();'],
		'of an include' => ['LogicException', "include __DIR__ . '/part.php';"],
		'of an include declaring nothing' => ['LogicException', "include __DIR__ . '/quiet.php';"],
	];

	/**
	 * @return iterable<string, array{0: string, 1: int, 2?: int}> and the number of findings in the files
	 */
	public static function provideExceptionSettings(): iterable
	{
		yield 'the defaults' => ['', 7];
		yield 'missing checked exceptions' => [self::Exceptions . self::Missing, 12];
		yield 'no implicit throws' => [self::Exceptions . "\t\timplicitThrows: false\n", 9];
		yield 'too wide throws off' => [self::Exceptions . "\t\tcheck:\n\t\t\ttooWideThrowType: false\n", 2];
		yield 'unchecked classes' => [
			self::Exceptions . "\t\tuncheckedExceptionClasses: [Error, RuntimeException]\n" . self::Missing,
			9,
		];

		yield 'checked classes' => [
			self::Exceptions . "\t\tcheckedExceptionClasses: [LogicException]\n" . self::Missing,
			8,
		];

		yield 'an unchecked pattern' => [
			self::Exceptions . "\t\tuncheckedExceptionRegexes: ['~^Json~']\n" . self::Missing,
			11,
		];

		yield 'a level without the check' => [self::Exceptions . self::Missing, 6, 2];
	}

	/**
	 * @dataProvider provideExceptionSettings
	 */
	public function testAFileIsJudgedAsAFunctionWithTheSameCode(
		string $settings,
		int $findings,
		int $level = 5
	): void
	{
		$this->setLevel($level);
		$this->identifiers = '(?:throws|missingType)\.';
		$this->configure($settings);
		$this->write(
			'src/functions.php',
			"/** @throws RuntimeException */\nfunction declares(): void\n{\n\tthrow new RuntimeException();\n}\n"
			. "function silent(): void\n{\n\techo 1;\n}\n",
		);
		$this->write(
			'src/part.php',
			"/**\n * @var int \$a\n * @throws RuntimeException\n */\ndeclares();\necho \$a;\n",
		);
		$this->write('src/quiet.php', "/** @var int \$a */\necho \$a;\n");
		$number = 0;
		$include = "\$a = rand(1, 9);\ninclude __DIR__ . '/part.php';\ninclude __DIR__ . '/quiet.php';\n";
		foreach (self::Bodies as [$throws, $code]) {
			$number++;
			$tag = $throws !== null ? ' * @throws ' . $throws . "\n" : '';
			$code = str_replace('unknown();', '$_GET[1]();', $code);
			$this->write('src/file' . $number . '.php', "/**\n * @var int \$a\n" . $tag . " */\n" . $code . "\n");
			$this->write(
				'src/function' . $number . '.php',
				"/**\n * @param int \$a\n" . $tag . " */\nfunction f" . $number . '(int $a): void { ' . $code . " }\n",
			);
			$include .= self::include('file' . $number);
		}

		$this->write('src/page.php', $include);
		$ofFiles = [];
		$ofFunctions = [];
		foreach ($this->findings([]) as $finding) {
			if (strpos($finding, 'file') === 0) {
				$ofFiles[] = $finding;
			} elseif (strpos($finding, 'function') === 0 && strpos($finding, 'functions') !== 0) {
				$ofFunctions[] = $finding;
			}
		}

		$expected = [];
		foreach ($ofFunctions as $finding) {
			$finding = preg_replace(
				['~^function(\d+)~', '~Function f\d+\(\)~', '~the PHPDoc contains~', '~^(\w+\.php):\d+(?=:File has)~'],
				['file$1', 'File', 'its header contains', '$1:4'],
				$finding,
			);
			$expected[] = str_replace(
				['in PHPDoc @throws tag', 'from the PHPDoc @throws tag'],
				['in the @throws tag of its header', 'from the @throws tag of its header'],
				(string) $finding,
			);
		}

		sort($expected);
		self::assertSame($expected, $ofFiles);
		self::assertCount($findings, $ofFiles);
	}

	public function testANamespacedFileIsJudged(): void
	{
		$this->identifiers = 'throws\.';
		$this->write(
			'src/void.php',
			"namespace A;\n/**\n * @var int \$a\n * @throws void\n */\nif (\$a === 1) {\n\tthrow new \\LogicException();\n}\n\$_GET['f']();\n",
		);
		$this->write(
			'src/wide.php',
			"namespace A;\n/**\n * @var int \$a\n * @throws \\LogicException\n */\necho \$a;\n",
		);
		$this->write('src/page.php', "\$a = 1;\n" . self::include('void') . self::include('wide'));
		$this->assertFindings([
			'void.php:8:File throws exception LogicException but its header contains @throws void.',
			'wide.php:5:File has LogicException in the @throws tag of its header but it\'s not thrown.',
		]);
	}

	/**
	 * @return iterable<string, array{array<string, string>, list<string>}>
	 */
	public static function provideIncludes(): iterable
	{
		$try = static fn (string $body): string => "\$a = rand(-9, 9);\ntry {\n\t" . $body
			. "\n} catch (LogicException \$e) {\n} catch (RuntimeException \$e) {\n}\n";
		$dead = static fn (string $class): string => 'Dead catch - ' . $class . ' is never thrown in the try block.';
		$include = "include __DIR__ . '/%s.php';";
		$at = static fn (string $file): string => str_replace('%s', $file, $include);
		$logic = 'page.php:5:' . $dead('LogicException');
		$runtime = 'page.php:6:' . $dead('RuntimeException');
		$page = static fn (string $body, array $findings): array => [['page' => $try($body)], $findings];

		yield 'a declared class' => $page($at('throws'), [$logic]);
		yield 'of an outside file' => $page($at('../lib/throws'), [$logic]);
		yield 'its value assigned' => $page('$v = ' . $at('throws'), [$logic]);
		yield 'its value returned' => $page('return ' . $at('throws'), [$logic]);
		yield 'by dirname()' => $page("include dirname(__FILE__) . '/throws.php';", [$logic]);
		yield 'by a path of the scope' => $page("\$n = 'throws';\ninclude __DIR__ . '/' . \$n . '.php';", [
			'page.php:6:' . $dead('LogicException'),
		]);

		yield 'by a path a call makes' => $page("include strval(__DIR__ . '/throws.php');", []);
		yield 'nothing thrown' => $page($at('nothing'), [$logic, $runtime]);
		yield 'nothing said' => $page($at('silent'), []);
		yield 'no Throwable' => $page($at('wrong'), []);
		yield 'described by the doc comment of a function' => $page($at('declaration'), []);
		yield 'a tag at the include' => $page("/** @throws LogicException */\n\t" . $at('throws'), [
			'page.php:7:' . $dead('RuntimeException'),
		]);

		yield 'another doc comment at the include' => $page("/** Loads. */\n\t" . $at('throws'), [
			'page.php:6:' . $dead('LogicException'),
		]);

		yield 'of two targets' => $page("include __DIR__ . (\$a > 0 ? '/throws.php' : '/nothing.php');", [$logic]);
		yield 'of two targets, one says nothing' => $page(
			"include __DIR__ . (\$a > 0 ? '/throws.php' : '/silent.php');",
			[],
		);

		yield 'in a function' => [
			['page' => "/** @throws void */\nfunction f(int \$a): void\n{\n\tinclude __DIR__ . '/throws.php';\n}\n"],
			['page.php:5:Function f() throws exception RuntimeException but the PHPDoc contains @throws void.'],
		];

		yield 'in a trait two classes use' => [
			[
				'page' => "trait T\n{\n\t/** @throws void */\n\tfunction f(int \$a): void\n\t{\n\t\tinclude __DIR__ . '/throws.php';\n\t}\n}\n"
					. "class A { use T; }\nclass B { use T; }\n",
			],
			[
				'page.php (in context of class A):7:Method A::f() throws exception RuntimeException but the PHPDoc contains @throws void.',
				'page.php (in context of class B):7:Method B::f() throws exception RuntimeException but the PHPDoc contains @throws void.',
			],
		];

		yield 'in a loop' => [
			[
				'page' => "\$a = 1;\nwhile (rand(0, 9) > 1) {\n\ttry {\n\t\t"
					. "include __DIR__ . '/throws.php';\n\t} catch (LogicException \$e) {\n\t}\n}\n",
			],
			['page.php:6:' . $dead('LogicException')],
		];
	}

	/**
	 * @param array<string, string> $files
	 * @param list<string> $expected
	 *
	 * @dataProvider provideIncludes
	 */
	public function testAnIncludeThrowsWhatTheHeaderDeclares(array $files, array $expected): void
	{
		$this->identifiers = '(?:throws\.void|catch\.)';
		$input = " * @var int \$a\n";
		$throwing = "if (\$a === 5) {\n\tthrow new RuntimeException();\n}\n";
		$this->write('src/throws.php', "/**\n" . $input . " * @throws RuntimeException\n */\n" . $throwing);
		$this->write('lib/throws.php', "/**\n" . $input . " * @throws RuntimeException\n */\n" . $throwing);
		$this->write('src/nothing.php', "/**\n" . $input . " * @throws void\n */\necho \$a;\n");
		$this->write('src/silent.php', "/** @var int \$a */\necho \$a;\n");
		$this->write('src/wrong.php', "/**\n" . $input . " * @throws ArrayObject\n */\necho \$a;\n");
		$this->write(
			'src/declaration.php',
			"/**\n" . $input . " * @throws RuntimeException\n */\nfunction declared(): void\n{\n}\necho \$a;\n",
		);
		foreach ($files as $file => $code) {
			$this->write('src/' . $file . '.php', $code);
		}

		sort($expected);
		$this->assertFindings($expected);
	}

	public function testAnEditOfTheTagsReanalysesTheIncluder(): void
	{
		$this->identifiers = '(?:catch\.|phpstan\.dumpType|return\.|deadCode\.)';
		$this->write(
			'src/page.php',
			"\$a = rand(-9, 9);\ntry {\n\t\$v = include __DIR__ . '/part.php';\n\t\\PHPStan\\dumpType(\$v);\n} catch (LogicException \$e) {\n}\n",
		);
		$dead = 'page.php:6:Dead catch - LogicException is never thrown in the try block.';
		$dumped = static fn (string $type): string => 'page.php:5:Dumped type: ' . $type;
		foreach ([
			['', [$dumped("'a'")]],
			[' * @throws RuntimeException', [$dumped("'a'"), $dead]],
			[' * @throws LogicException', [$dumped("'a'")]],
			[' * @return string', [$dumped('string')]],
			[" * @return non-empty-string\n * @throws void", [$dumped('non-empty-string'), $dead]],
			[' * @return int', [$dumped('int'), 'part.php:6:File should return int by its header but returns string.']],
			[
				' * @return never',
				[
					'page.php:5:Unreachable statement - code above always terminates.',
					'part.php:6:File with @return never in its header should never return but return statement found.',
				],
			],
		] as [$tags, $expected]) {
			$this->write('src/part.php', "/**\n * @var int \$a\n" . $tags . "\n */\nreturn \$a > 0 ? 'a' : 'a';\n");
			self::assertSame($expected, $this->findings([]), $tags);
		}
	}

	public function testTheValuesAreJudgedAsThoseOfAFunction(): void
	{
		$this->identifiers = '(?:phpstan\.dumpType|return\.|class\.notFound|deadCode\.)';
		$cases = [
			'rows' => [
				'array<string, int>',
				"if (\$a > 1) {\n\treturn;\n}\nif (\$a < 0) {\n\treturn 'a';\n}\n"
				. "if (\$a === 0) {\n\treturn ['a' => 1];\n}\n",
				'array<string, int>',
			],
			'one' => ['int', "if (\$a > 1) {\n\treturn 5;\n}\n", 'int'],
			'nothing' => ['void', "if (\$a > 1) {\n\treturn 5;\n}\n", '1|5'],
			'never' => ['never', "echo \$a;\n", null],
			'ends' => ['never', "echo \$a;\nexit;\n", null],
			'unknown' => ['Missing\\Row', "return \$a;\n", 'Missing\\Row'],
			'unresolvable' => ['int&string', "return \$a;\n", 'int'],
			'outside' => ['list<int>', "return \$a;\n", 'list<int>'],
			'outside_ends' => ['never', "echo \$a;\n", null],
		];
		$expected = [
			'rows.php:4:File should return array<string, int> by its header but return statement is missing.',
			'rows.php:7:File should return array<string, int> by its header but empty return statement found.',
			'rows.php:10:File should return array<string, int> by its header but returns string.',
			'nothing.php:7:File with @return void in its header returns int but should not return anything.',
			'never.php:4:File with @return never in its header should always throw an exception or terminate script execution but'
				. ' doesn\'t do that.',
			'unknown.php:6:File should return Missing\\Row by its header but returns int.',
			'unknown.php:4:PHPDoc tag @return contains unknown class Missing\\Row.',
			'unresolvable.php:4:PHPDoc tag @return contains unresolvable type.',
		];
		foreach ($cases as $name => [$type, $code, $seen]) {
			$directory = strpos($name, 'outside') === 0 ? 'lib' : 'src';
			$this->write(
				$directory . '/' . $name . '.php',
				"/**\n * @var int \$a\n * @return " . $type . "\n */\n" . $code,
			);
			$this->write(
				'src/page_' . $name . '.php',
				"\$a = rand(-9, 9);\n\$v = include __DIR__ . '/../" . $directory . '/' . $name . ".php';\n\\PHPStan\\dumpType(\$v);\n",
			);
			$expected[] = 'page_' . $name . '.php:4:' . ($seen !== null
				? 'Dumped type: ' . $seen
				: 'Unreachable statement - code above always terminates.');
		}

		sort($expected);
		$this->assertFindings($expected);
	}

	private function configure(string $settings): void
	{
		$file = $this->directory . '/phpstan.neon';
		file_put_contents($file, file_get_contents($file) . $settings);
	}

}
