<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Integration;

use function sort;
use function sprintf;
use function str_replace;

/**
 * `@orisai-spaghetti-var-clobbered`: a variable a file uses for itself, outside the analysed paths or in an open project.
 */
final class ClobberedVariableTest extends AnalysedDirectoryCase
{

	private const Outside = 'Included file lib/%s.php is outside the analysed paths: what it does is not followed.';

	private const NotNeeded = 'PHPDoc tag @orisai-spaghetti-var-clobbered is ignored in %s: '
		. 'every includer is known and the code tells what it writes.';

	public function testTheVariableIsNotToBeCountedOnAfterTheInclude(): void
	{
		$before = "\$i = 1;\n";
		$dump = "\\PHPStan\\dumpType(compact('i'));\n";
		$header = "/** @orisai-spaghetti-var-clobbered \$i a counter */\n";
		$loop = "for (\$i = 0; \$i < 5; \$i++) {\n}\n";
		$read = 'Variable $i read after the include is overwritten by included file lib/%s.php, which declares it as clobbered.';
		$cases = [
			'written' => [$header . $loop, $before . '%s' . $dump, true],
			'written_sometimes' => [$header . "if (rand(0, 1) === 1) {\n\t\$i = 5;\n}\n", $before . '%s' . $dump, true],
			'by_name' => [$header . "extract(\$_GET);\n", $before . '%s' . $dump, true],
			'also_an_input' => [
				"/**\n * @var int \$i\n * @orisai-spaghetti-var-clobbered \$i\n */\n\$i = \$i + 1;\n",
				$before . '%s' . $dump,
				true,
			],
			'written_again' => [$header . $loop, $before . "%s\$i = 1;\n" . $dump, false],
			'not_read' => [$header . $loop, $before . '%s', false],
			'created' => [$header . $loop, '%s' . $dump, true],
		];
		$expected = [];
		foreach ($cases as $name => [$file, $page, $isRead]) {
			$this->write('lib/' . $name . '.php', $file);
			$this->write('src/' . $name . '.php', sprintf($page, self::include('../lib/' . $name)));
			$line = $name === 'created' ? 2 : 3;
			if ($isRead) {
				$expected[] = $name . '.php:' . $line . ':'
					. sprintf($name === 'created' ? str_replace('overwritten', 'defined', $read) : $read, $name);
				$expected[] = $name . '.php:' . ($line + 1) . ':Dumped type: array{i?: mixed}';
			} elseif ($name === 'written_again') {
				$expected[] = $name . '.php:5:Dumped type: array{i: 1}';
			}

			$expected[] = $name . '.php:' . $line . ':' . sprintf(self::Outside, $name);
		}

		sort($expected);
		$this->assertFindings($expected);
	}

	public function testTheDeclaredOutputCountsOverTheTag(): void
	{
		$this->write(
			'lib/part.php',
			"/**\n * @orisai-spaghetti-var-out int \$i\n * @orisai-spaghetti-var-clobbered \$i\n */\n\$i = 1;\n",
		);
		$this->write('src/page.php', self::include('../lib/part') . "\\PHPStan\\dumpType(compact('i'));\n");
		$this->assertFindings([
			'page.php:2:' . sprintf(self::Outside, 'part'),
			'page.php:3:Dumped type: array{i: int}',
		]);
	}

	public function testAFileBetweenPassesItOn(): void
	{
		$this->write('lib/deep.php', "/** @orisai-spaghetti-var-clobbered \$i */\nextract(\$_GET);\n");
		$this->write('src/middle.php', "/** @var int \$a */\necho \$a;\n" . self::include('../lib/deep'));
		$this->write(
			'src/page.php',
			"\$a = \$i = 1;\n" . self::include('middle') . "\\PHPStan\\dumpType(compact('i'));\n",
		);
		$this->assertFindings([
			'middle.php:4:' . sprintf(self::Outside, 'deep'),
			'page.php:3:Variable $i read after the include is overwritten by included file src/middle.php,'
				. ' which does not declare it as an output.',
			'page.php:4:Dumped type: array{i?: mixed}',
		]);
	}

	public function testInAClosedProjectTheTagIsReportedAndDoesNothing(): void
	{
		$tag = "/** @orisai-spaghetti-var-clobbered \$i */\n";
		$write = "\$i = 'a';\n";
		$page = "\$i = 1;\n" . self::include('a') . "\\PHPStan\\dumpType(compact('i'));\n";
		$this->assertCases([
			'without' => [['a' => "\n" . $write, 'page' => $page], ["page.php:4:Dumped type: array{i: 'a'}"]],
			'only_tag' => [
				['a' => $tag . $write, 'page' => $page],
				['a.php:2:' . sprintf(
					self::NotNeeded,
					'a file of a closed project',
				), "page.php:4:Dumped type: array{i: 'a'}"],
			],
			'before_the_header' => [
				['a' => $tag . "/** @var int \$b */\necho \$b;\n"],
				['a.php:2:' . sprintf(
					self::NotNeeded,
					'a file of a closed project',
				), 'page.php:2:Variable $b of included file src/before_the_header/a.php is not defined.'],
			],
			'in_the_header' => [
				[
					'a' => "/**\n * @var int \$b\n * @orisai-spaghetti-var-clobbered \$i\n */\n" . $write . "echo \$b;\n",
					'page' => "\$b = 1;\n" . $page,
				],
				[
					'a.php:4:' . sprintf(self::NotNeeded, 'a file of a closed project'),
					'page.php:4:Variable $i read after the include is overwritten by included file src/in_the_header/a.php,'
						. ' which does not declare it as an output.',
					"page.php:5:Dumped type: array{i: 'a'}",
				],
			],
			'without_variable' => [
				['a' => "echo 1;\n/** @orisai-spaghetti-var-clobbered */\necho 2;\n"],
				['a.php:3:' . sprintf(self::NotNeeded, 'a file of a closed project')],
			],
			'not_included' => [
				['a' => "echo 1;\n", 'c' => $tag . "echo 1;\n"], ['c.php:2:' . sprintf(
					self::NotNeeded,
					'a file of a closed project',
				)]],
		]);
	}

	public function testInAnOpenProjectAFileWithAHeaderNamesWhatItWrites(): void
	{
		$this->openProject();
		$undeclared = 'File may overwrite variable $%s of its includer, which its header does not declare.';
		$input = "/** @var list<int> \$rows */\n";
		$loop = "foreach (\$rows as \$i => \$row) {\n\techo \$row;\n}\n";
		$rows = "\$rows = [1];\n" . self::include('a');
		$this->assertCases([
			'loop' => [
				['a' => $input . $loop, 'page' => $rows],
				['a.php:2:' . sprintf($undeclared, 'i'), 'a.php:2:' . sprintf($undeclared, 'row')],
			],
			'never_included' => [
				['a' => "echo 1;\n", 'b' => $input . $loop],
				['b.php:2:' . sprintf($undeclared, 'i'), 'b.php:2:' . sprintf($undeclared, 'row')],
			],
			'named' => [
				[
					'a' => "/**\n * @var list<int> \$rows\n * @orisai-spaghetti-var-clobbered \$i a counter\n"
						. " * @orisai-spaghetti-var-clobbered \$row\n */\n" . $loop,
					'page' => $rows,
				],
				[],
			],
			'without_header' => [['a' => "\n\$i = 1;\n"], []],
			'internal' => [
				['a' => "/**\n * @internal\n * @var list<int> \$rows\n */\n" . $loop, 'page' => $rows],
				[],
			],
			'an_input' => [['a' => "/** @var int \$a */\n\$a = \$a + 1;\n", 'page' => "\$a = 1;\n" . self::include(
				'a',
			)], []],
			'an_output' => [
				['a' => "/** @orisai-spaghetti-var-out int \$a */\n\$a = 1;\n\$b = 2;\n"],
				['a.php:2:' . sprintf($undeclared, 'b')],
			],
			'unset' => [
				['a' => $input . "\$first = reset(\$rows);\nunset(\$first, \$_GET['a']);\n", 'page' => $rows],
				['a.php:2:' . sprintf($undeclared, 'first')],
			],
			'through_an_include' => [
				[
					'a' => "/** @var int \$a */\necho \$a;\ninclude __DIR__ . '/b.php';\n",
					'b' => "\n\$b = 1;\n",
					'page' => "\$a = 1;\n" . self::include('a'),
				],
				['a.php:2:' . sprintf($undeclared, 'b')],
			],
			'an_output_of_what_it_includes' => [
				[
					'a' => "/** @var int \$a */\necho \$a;\ninclude __DIR__ . '/b.php';\n",
					'b' => "/** @orisai-spaghetti-var-out int \$b */\n\$b = 1;\n",
					'page' => "\$a = 1;\n" . self::include('a'),
				],
				['a.php:2:' . sprintf($undeclared, 'b')],
			],
			'by_name' => [
				[
					'a' => "/** @var array<string, int> \$a */\nextract(\$a);\n\$b = 1;\n",
					'page' => "\$a = [];\n" . self::include('a'),
				],
				['a.php:2:' . sprintf($undeclared, 'b')],
			],
		]);
	}

	public function testInAnOpenProjectATagThatSaysNothingIsReported(): void
	{
		$this->openProject();
		$tag = "/** @orisai-spaghetti-var-clobbered \$i */\n";
		$unused = 'a.php:2:PHPDoc tag @orisai-spaghetti-var-clobbered names variable $i, which %s.';
		$notWritten = sprintf($unused, 'neither the file nor what it includes writes');
		$this->assertCases([
			'not_written' => [['a' => $tag . "echo 1;\n"], [$notWritten]],
			'read_only' => [['a' => $tag . "echo \$i ?? 1;\n"], [$notWritten]],
			'written' => [['a' => $tag . "\$i = 1;\n"], []],
			'by_name' => [['a' => $tag . "extract(\$_GET);\n"], []],
			'by_reference' => [
				['a' => $tag . "\$f = \$_GET['f'];\n\$f(\$i);\n"],
				[
					'a.php:2:File may overwrite variable $f of its includer, which its header does not declare.',
					'page.php:2:Included file src/by_reference/a.php reads $i, which is not defined here.',
				],
			],
			'included' => [['a' => $tag . self::include('b'), 'b' => "\n\$i = 1;\n"], []],
			'as_a_global' => [['a' => $tag . "function count_rows(): void\n{\n\tglobal \$i;\n\t\$i = 1;\n}\n\ncount_rows();\n"], []],
			'as_a_global_deeper' => [
				[
					'a' => $tag . self::include('b'),
					'b' => "\nfunction count_columns(): void\n{\n\tglobal \$i;\n\t\$i = 1;\n}\n\ncount_columns();\n",
				],
				[],
			],
			'an_output' => [
				['a' => "/**\n * @orisai-spaghetti-var-clobbered \$i\n * @orisai-spaghetti-var-out int \$i\n */\n\$i = 1;\n"],
				['a.php:3:PHPDoc tag @orisai-spaghetti-var-clobbered names variable $i, which the header declares as an output.'],
			],
			'without_variable' => [
				['a' => "/**\n * @var int \$a\n * @orisai-spaghetti-var-clobbered i\n */\necho \$a;\n", 'page' => "\$a = 1;\n" . self::include(
					'a',
				)],
				['a.php:4:PHPDoc tag @orisai-spaghetti-var-clobbered has invalid value (i): it needs a variable.'],
			],
			'outside_the_header' => [
				['a' => "echo 1;\n" . $tag . "echo 2;\n"],
				['a.php:3:PHPDoc tag @orisai-spaghetti-var-clobbered is only read in the file\'s header doc block; here it is ignored.'],
			],
			'internal' => [
				['a' => "/**\n * @internal\n * @orisai-spaghetti-var-clobbered \$i\n */\n\$i = 1;\n"],
				['a.php:4:' . sprintf(self::NotNeeded, 'an @internal file')],
			],
		]);
	}

	public function testInAnOpenProjectAnIncluderIsToldWhatTheTagSays(): void
	{
		$this->openProject();
		$tag = "/** @orisai-spaghetti-var-clobbered \$i */\n";
		$page = "\$i = 1;\n" . self::include('a') . "\\PHPStan\\dumpType(compact('i'));\n";
		$read = 'page.php:3:Variable $i read after the include %s by included file src/%s/a.php, which declares it as clobbered.';
		$this->assertCases([
			'written' => [
				['a' => $tag . "\$i = 'a';\n", 'page' => $page],
				[sprintf($read, 'is overwritten', 'written'), "page.php:4:Dumped type: array{i: 'a'}"],
			],
			'sometimes' => [
				['a' => $tag . "if (rand(0, 1) === 1) {\n\t\$i = 'a';\n}\n", 'page' => $page],
				[sprintf($read, 'may be overwritten', 'sometimes'), "page.php:4:Dumped type: array{i: 1|'a'}"],
			],
			'by_name' => [
				['a' => $tag . "extract(\$_GET);\n", 'page' => $page],
				[sprintf($read, 'is overwritten', 'by_name'), 'page.php:4:Dumped type: array{i?: mixed}'],
			],
			'checked_as_a_header' => [
				['a' => "/**\n * @orisai-spaghetti-var-clobbered \$i\n * @return int\n */\n\$i = 1;\n\nreturn 'a';\n"],
				[],
			],
		]);
	}

}
