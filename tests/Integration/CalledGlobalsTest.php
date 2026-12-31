<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Integration;

/**
 * A variable a function called earlier may define as a global, which no scope of PHPStan has.
 */
final class CalledGlobalsTest extends AnalysedDirectoryCase
{

	private const Input = "/** @var int \$x */\necho \$x;\n";

	private const Read = "echo \$x;\n";

	private const Call = "calledDefine();\n";

	protected function setUp(): void
	{
		parent::setUp();
		$binds = "\tglobal \$x;\n\t\$x = 1;\n";
		$this->write(
			'src/functions.php',
			"function calledDefine(): void\n{\n" . $binds . "}\n\n"
			. "function calledDeep(): void\n{\n\tcalledDeeper();\n}\n\n"
			. "function calledDeeper(): void\n{\n\tcalledDefine();\n}\n\n"
			. "function calledTooDeep(): void\n{\n\tcalledDeepest();\n}\n\n"
			. "function calledDeepest(): void\n{\n\tcalledDeep();\n}\n\n"
			. "function calledRecursive(): void\n{\n\tcalledRecursive();\n\t\$GLOBALS['x'] = 1;\n}\n\n"
			. "function calledByName(string \$name): void\n{\n\tglobal \$\$name;\n\t\$\$name = 1;\n}\n\n"
			. "function calledOther(): void\n{\n\tglobal \$y;\n\t\$y = \$GLOBALS['x'] ?? 1;\n}\n\n"
			. "function calledUnknown(CalledSetter \$setter): void\n{\n\t\$setter->set();\n}\n\n"
			. "class CalledSetter\n{\n\n\tpublic function set(): void\n\t{\n" . $binds . "\t}\n\n}\n",
		);
	}

	public function testAnInputOfAnIncludedFile(): void
	{
		$undefined = static fn (string $directory): string => ':Variable $x of included file src/' . $directory . '/a.php ';
		$possibly = static fn (string $directory): string => $undefined($directory) . 'might not be defined.';
		$certain = static fn (string $directory): string => $undefined($directory) . 'is not defined.';
		$a = self::include('a');
		$files = ['a' => self::Input];
		$this->assertCases([
			'direct' => [$files + ['page' => self::Call . $a], ['page.php:3' . $possibly('direct')]],
			'deep' => [$files + ['page' => "calledDeep();\n" . $a], ['page.php:3' . $possibly('deep')]],
			'tooDeep' => [$files + ['page' => "calledTooDeep();\n" . $a], ['page.php:3' . $certain('tooDeep')]],
			'recursive' => [$files + ['page' => "calledRecursive();\n" . $a], ['page.php:3' . $possibly('recursive')]],
			'byName' => [$files + ['page' => "calledByName('x');\n" . $a], ['page.php:3' . $possibly('byName')]],
			'other' => [$files + ['page' => "calledOther();\n" . $a], ['page.php:3' . $certain('other')]],
			'method' => [
				$files + ['page' => "\$setter = new \\CalledSetter();\n\$setter->set();\n" . $a],
				['page.php:4' . $possibly('method')],
			],
			'unknownCallee' => [
				$files + ['page' => "calledUnknown(new \\CalledSetter());\n" . $a],
				['page.php:3' . $certain('unknownCallee')],
			],
			'closure' => [
				$files + ['page' => "(function (): void {\n\tglobal \$x;\n\t\$x = 1;\n})();\n" . $a],
				['page.php:6' . $possibly('closure')],
			],
			'callbackName' => [
				$files + ['page' => "array_map('calledDeep', [1]);\n" . $a],
				['page.php:3' . $possibly('callbackName')],
			],
			'callbackOfAMethod' => [
				$files + ['page' => "\$setter = new \\CalledSetter();\narray_map([\$setter, 'set'], [1]);\n" . $a],
				['page.php:4' . $possibly('callbackOfAMethod')],
			],
			'callbackClosure' => [
				$files + ['page' => "array_map(static function (int \$i): void {\n\tcalledDefine();\n}, [1]);\n" . $a],
				['page.php:5' . $possibly('callbackClosure')],
			],
			'callbackOther' => [
				$files + ['page' => "array_map('calledOther', [1]);\nstrlen('calledDefine');\n" . $a],
				['page.php:4' . $certain('callbackOther')],
			],
			'variableFunction' => [
				$files + ['page' => "\$name = 'calledDefine';\n\$name();\n" . $a],
				['page.php:4' . $possibly('variableFunction')],
			],
			'variableClosure' => [
				$files + ['page' => "\$run = static function (): void {\n\tcalledDefine();\n};\n\$run();\n" . $a],
				['page.php:6' . $possibly('variableClosure')],
			],
			'literalName' => [
				$files + ['page' => "(function (): void {\n\tglobal \${'y'};\n\t\${'y'} = 1;\n})();\n" . $a],
				['page.php:6' . $certain('literalName')],
			],
			'notCalled' => [
				$files + ['page' => "function calledNever(): void\n{\n\tglobal \$x;\n\t\$x = 1;\n}\n\n" . $a],
				['page.php:8' . $certain('notCalled')],
			],
			'callAfter' => [$files + ['page' => $a . self::Call], ['page.php:2' . $certain('callAfter')]],
			'loop' => [
				$files + ['page' => "while (rand(0, 1) === 1) {\n\t" . $a . "\t" . self::Call . "}\n"],
				['page.php:3' . $possibly('loop')],
			],
			'inFunction' => [
				$files + ['page' => "function calledIncluder(): void\n{\n\t" . self::Call . "\t" . $a . "}\n"],
				['page.php:5' . $certain('inFunction')],
			],
			'inIncluded' => [
				$files + ['page' => self::include('m') . $a, 'm' => self::include('b'), 'b' => self::Call],
				['page.php:3' . $possibly('inIncluded')],
			],
			'inIncluder' => [
				$files + ['page' => self::Call . self::include('m'), 'm' => self::include('n'), 'n' => $a],
				['n.php:2' . $possibly('inIncluder')],
			],
			'inOneIncluder' => [
				$files + ['page' => self::Call . self::include('m'), 'other' => self::include('m'), 'm' => $a],
				['m.php:2' . $possibly('inOneIncluder')],
			],
			'afterInIncluder' => [
				$files + ['page' => self::include('m') . self::Call, 'm' => $a],
				['m.php:2' . $certain('afterInIncluder')],
			],
			'oneIncluderInFunction' => [
				$files + [
					'page' => "function calledAround(): void\n{\n\t" . self::include('m') . "}\n",
					'm' => self::Call . self::include('n'),
					'other' => self::include('n'),
					'n' => $a,
				],
				['n.php:2' . $certain('oneIncluderInFunction')],
			],
			'includerInFunction' => [
				$files + [
					'page' => self::Call . "function calledOuter(): void\n{\n\t" . self::include('m') . "}\n",
					'm' => self::Call . $a,
				],
				['m.php:3' . $certain('includerInFunction')],
			],
			'alsoInFunction' => [
				$files + [
					'page' => "function calledBeside(): void\n{\n\t" . self::Call . "\t" . self::include('m') . "}\n\n"
						. self::include('m'),
					'm' => $a,
				],
				['m.php:2' . $certain('alsoInFunction')],
			],
			'cycle' => [
				$files + ['page' => self::include('m'), 'm' => $a . self::include('n'), 'n' => self::include('m')],
				[
					'm.php:2' . $certain('cycle'),
					'm.php:3:File n.php is included in a cycle of plain includes (m.php, n.php).',
					'n.php:2:File m.php is included in a cycle of plain includes (m.php, n.php).',
				],
			],
		]);
	}

	public function testAReadOfAnIncludedFile(): void
	{
		$undefined = static fn (string $file): string => ':Included file src/' . $file . '.php reads $x, which ';
		$possibly = static fn (string $file): string => $undefined($file) . 'might not be defined here.';
		$certain = static fn (string $file): string => $undefined($file) . 'is not defined here.';
		$a = self::include('a');
		$m = self::include('m');
		$this->assertCases([
			'direct' => [['page' => self::Call . $a, 'a' => self::Read], ['page.php:3' . $possibly('direct/a')]],
			'callAfter' => [['page' => $a . self::Call, 'a' => self::Read], ['page.php:2' . $certain('callAfter/a')]],
			'inRead' => [['a' => self::Call . self::Read], ['page.php:2' . $possibly('inRead/a')]],
			'inReadAfter' => [['a' => self::Read . self::Call], ['page.php:2' . $certain('inReadAfter/a')]],
			'oneRead' => [
				['a' => self::Read . self::Call . self::Read],
				['page.php:2' . $certain('oneRead/a')],
			],
			'passedOn' => [
				['page' => self::Call . $m, 'm' => $a, 'a' => self::Read],
				['page.php:3' . $possibly('passedOn/m')],
			],
			'between' => [
				['page' => $m, 'm' => self::include('b') . $a, 'b' => self::Call, 'a' => self::Read],
				['page.php:2' . $possibly('between/m')],
			],
			'oneOfTwo' => [
				['page' => $m, 'm' => self::include('b') . self::Call . $a, 'b' => self::Read, 'a' => self::Read],
				['page.php:2' . $certain('oneOfTwo/m')],
			],
			'alsoInFunction' => [
				[
					'page' => $m,
					'm' => self::Call . "function calledReading(): void\n{\n\t" . $a . "}\n\n" . $a . self::include(
						'b',
					),
					'a' => self::Read,
					'b' => "echo 1;\n",
				],
				[
					'm.php:5' . $certain('alsoInFunction/a'),
					'page.php:2' . $possibly('alsoInFunction/m'),
				],
			],
			'inFunction' => [
				[
					'page' => "function calledReader(): void\n{\n\t" . $a . "}\n",
					'a' => self::Call . self::Read,
				],
				['page.php:4' . $certain('inFunction/a')],
			],
		]);
	}

	public function testAnEditIsSeen(): void
	{
		$function = static fn (string $name): string => "function calledEdited(): void\n{\n\tglobal \$" . $name . ";\n\t\$"
			. $name . " = 1;\n}\n";
		$this->write('src/edited.php', $function('y'));
		$this->write('src/page.php', "calledEdited();\n" . self::include('m'));
		$this->write('src/m.php', self::include('a'));
		$this->write('src/a.php', self::Input);
		$possibly = ['m.php:2:Variable $x of included file src/a.php might not be defined.'];
		$certain = ['m.php:2:Variable $x of included file src/a.php is not defined.'];
		self::assertSame($certain, $this->findings([]));

		$this->write('src/edited.php', $function('x'));
		self::assertSame($possibly, $this->findings([]));

		$this->write('src/page.php', self::include('m') . "calledEdited();\n");
		self::assertSame($certain, $this->findings([]));

		$this->write('src/new.php', "calledEdited();\n" . self::include('m'));
		self::assertSame($possibly, $this->findings([]));

		$this->write('src/new.php', "calledEdited();\n");
		self::assertSame($certain, $this->findings([]));
	}

}
