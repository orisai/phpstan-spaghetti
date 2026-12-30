<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Integration;

/**
 * An input the header declares that an include of the file overwrites with another type.
 */
final class HeaderVariableIncludeTypeTest extends AnalysedDirectoryCase
{

	private const Page = "\$x = 1;\n";

	private const Input = "/** @var int \$x */\necho \$x;\n";

	private const Text = "\$x = 'text';\n";

	private const Expects = ':Variable $x declared by the file header expects int, ';

	public function testAnInputAnIncludedFileOverwrites(): void
	{
		$assigned = self::Expects . 'string assigned by included file src/';
		$b = self::include('b');
		$once = self::include('b', 'include_once');
		$text = ['page' => self::Page . self::include('a'), 'b' => self::Text];
		$this->write('lib/described.php', "/** @orisai-spaghetti-var-out string \$x */\n" . self::Text);
		$this->write('lib/plain.php', self::Text);
		$this->assertCases([
			'plain' => [$text + ['a' => self::Input . $b], ['a.php:4' . $assigned . 'plain/b.php.']],
			'nested' => [
				$text + ['a' => self::Input . self::include('m'), 'm' => $b],
				['a.php:4' . $assigned . 'nested/b.php, through src/nested/m.php.'],
			],
			'nestedDeclared' => [
				$text + ['a' => self::Input . self::include('m'), 'm' => self::Input . $b],
				[
					'a.php:4' . $assigned . 'nestedDeclared/b.php, through src/nestedDeclared/m.php.',
					'm.php:4' . $assigned . 'nestedDeclared/b.php.',
				],
			],
			'conditional' => [
				$text + ['a' => self::Input . "if (rand(0, 1) === 1) {\n\t" . $b . "}\n"],
				['a.php:5' . $assigned . 'conditional/b.php.'],
			],
			'afterReturn' => [
				$text + ['a' => self::Input . "if (rand(0, 1) === 1) {\n\treturn;\n}\n" . $b],
				['a.php:7' . $assigned . 'afterReturn/b.php.'],
			],
			'conditionalWrite' => [
				['b' => "if (rand(0, 1) === 1) {\n\t" . self::Text . "}\n", 'a' => self::Input . $b] + $text,
				['a.php:4' . self::Expects . 'int|string assigned by included file src/conditionalWrite/b.php.'],
			],
			'oneTarget' => [
				$text + [
					'a' => self::Input . "\$name = rand(0, 1) === 1 ? 'b' : 'c';\ninclude __DIR__ . '/' . \$name . '.php';\n",
					'c' => "echo 1;\n",
				],
				['a.php:5' . $assigned . 'oneTarget/b.php.'],
			],
			'loop' => [
				$text + ['a' => self::Input . "while (rand(0, 1) === 1) {\n\t" . $b . "}\n"],
				['a.php:5' . $assigned . 'loop/b.php.'],
			],
			'byName' => [
				['b' => self::Text . "extract(\$_GET);\n", 'a' => self::Input . $b] + $text,
				['a.php:4' . $assigned . 'byName/b.php.'],
			],
			'maybeByName' => [
				[
					'b' => "if (rand(0, 1) === 1) {\n\t" . self::Text . "}\nextract(\$_GET);\n",
					'a' => self::Input . $b,
				] + $text,
				['a.php:4' . self::Expects . 'int|string possibly assigned by included file src/maybeByName/b.php.'],
			],
			'once' => [$text + ['a' => self::Input . $once . $once], ['a.php:4' . $assigned . 'once/b.php.']],
			'onceBefore' => [
				['page' => $once . self::Page . self::include('a'), 'a' => self::Input . $once] + $text,
				[],
			],
			'byReference' => [
				[
					'b' => "/** @param-out string \$to */\nfunction overwrite(int &\$to): void\n{\n\t\$to = 'text';\n}\n\noverwrite(\$x);\n",
					'a' => self::Input . $b,
				] + $text,
				['a.php:4' . $assigned . 'byReference/b.php.'],
			],
			'optional' => [
				$text + ['a' => "/** @orisai-spaghetti-var-optional int \$x */\necho \$x ?? 1;\n" . $b],
				['a.php:4' . $assigned . 'optional/b.php.'],
			],
			'alsoOutput' => [
				$text + ['a' => "/**\n * @var int \$x\n * @orisai-spaghetti-var-out string \$x\n */\necho \$x;\n" . $b],
				[],
			],
			'alsoOutputWrong' => [
				$text + ['a' => "/**\n * @var int \$x\n * @orisai-spaghetti-var-out int \$x\n */\necho \$x;\n" . $b],
				[
					'a.php:7:Variable $x declared as output by the file header expects int, string given at the end of the file, '
					. 'written by included file src/alsoOutputWrong/b.php.',
				],
			],
			'outside' => [
				$text + ['a' => self::Input . self::include('../../lib/described') . self::include('../../lib/plain')],
				[
					'a.php:4:Included file lib/described.php is outside the analysed paths: what it does is not followed.',
					'a.php:4' . self::Expects . 'string assigned by included file lib/described.php.',
					'a.php:5' . self::Expects . 'string assigned by included file lib/plain.php.',
				],
			],
			'rightType' => [['b' => "\$x = 2;\n", 'a' => self::Input . $b] + $text, []],
			'wrongBefore' => [
				['b' => "if (rand(0, 1) === 1) {\n\t\$x = 2;\n}\n", 'a' => self::Input . self::Text . $b] + $text,
				['a.php:4' . self::Expects . 'string assigned.'],
			],
			'resultAssigned' => [
				['b' => self::Text . "\nreturn 1;\n", 'a' => self::Input . '$x = ' . $b] + $text,
				[],
			],
			'notFollowed' => [
				$text + ['a' => self::Input . "include \$_GET['file'];\n"],
				['a.php:4:Path of the included file cannot be resolved to specific files.'],
			],
			'inFunction' => [
				$text + ['a' => self::Input . "function overwriting(): void\n{\n\t" . $b . "}\n"],
				[],
			],
		]);
	}

	public function testAnInputAFunctionTheIncludedFileCallsOverwrites(): void
	{
		$global = static fn (string $name, string $code, string $parameters = ''): string => 'function ' . $name . '('
			. $parameters . "): void\n{\n\tglobal \$x;\n\t" . $code . "\n}\n\n";
		$this->write(
			'src/functions.php',
			$global('writeText', "\$x = 'text';") . $global('writeInt', '$x = 1;') . $global('readOnly', 'echo $x;')
			. $global('writeRepaired', "\$x = 'text';\n\t\$x = 1;") . $global('writeGiven', '$x = $given;', 'string $given')
			. "function writeDeep(): void\n{\n\twriteText();\n}\n\n"
			. "function writeArray(): void\n{\n\t\$GLOBALS['x'] = 'text';\n}\n",
		);
		$possibly = 'a.php:4' . self::Expects . 'string possibly assigned by included file src/';
		$files = ['page' => self::Page . self::include('a'), 'a' => self::Input . self::include('b')];
		$this->assertCases([
			'global' => [$files + ['b' => "writeText();\n"], [$possibly . 'global/b.php.']],
			'deep' => [$files + ['b' => "writeDeep();\n"], [$possibly . 'deep/b.php.']],
			'array' => [$files + ['b' => "writeArray();\n"], [$possibly . 'array/b.php.']],
			'nested' => [
				$files + ['b' => self::include('c'), 'c' => "writeText();\n"],
				[$possibly . 'nested/c.php, through src/nested/b.php.'],
			],
			'notWrong' => [$files + ['b' => "writeInt();\nreadOnly();\nwriteRepaired();\nwriteGiven('text');\n"], []],
			'replaced' => [$files + ['b' => "writeText();\n\$x = 1;\n"], []],
			'runsInFunction' => [
				[
					'page' => "function pageOf(): void\n{\n\t" . self::Page . "\t" . self::include('a') . "}\n",
					'b' => "writeText();\n",
				] + $files,
				[],
			],
			'cycle' => [
				$files + ['b' => "writeText();\n" . self::include('b', 'include_once')],
				[$possibly . 'cycle/b.php.'],
			],
		]);
	}

	public function testAnEditOfTheIncludedFileIsSeen(): void
	{
		$this->write('src/page.php', self::Page . self::include('a'));
		$this->write('src/a.php', self::Input . self::include('m'));
		$this->write('src/m.php', self::include('b'));
		$this->write('src/b.php', "\$x = 2;\n");
		self::assertSame([], $this->findings([]));

		$this->write('src/b.php', self::Text);
		$by = ' assigned by included file src/b.php, through src/m.php.';
		self::assertSame(['a.php:4' . self::Expects . 'string' . $by], $this->findings([]));

		$this->write('src/functions.php', "function edited(): void\n{\n\tglobal \$x;\n\t\$x = 1;\n}\n");
		$this->write('src/b.php', "edited();\n");
		self::assertSame([], $this->findings([]));

		$this->write('src/functions.php', "function edited(): void\n{\n\tglobal \$x;\n\t\$x = 'text';\n}\n");
		self::assertSame(['a.php:4' . self::Expects . 'string possibly' . $by], $this->findings([]));
	}

}
