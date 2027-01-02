<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Integration;

use function sort;
use function sprintf;
use function str_replace;

/**
 * `@orisai-spaghetti-var-clobbered`: a variable a file outside the analysed paths uses for itself.
 */
final class ClobberedVariableTest extends AnalysedDirectoryCase
{

	private const Outside = 'Included file lib/%s.php is outside the analysed paths: what it does is not followed.';

	private const NotNeeded = 'PHPDoc tag @orisai-spaghetti-var-clobbered is ignored in an analysed file, whose code tells what it writes.';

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

	public function testInAnAnalysedFileTheTagIsReportedAndDoesNothing(): void
	{
		$tag = "/** @orisai-spaghetti-var-clobbered \$i */\n";
		$write = "\$i = 'a';\n";
		$page = "\$i = 1;\n" . self::include('a') . "\\PHPStan\\dumpType(compact('i'));\n";
		$this->assertCases([
			'without' => [['a' => "\n" . $write, 'page' => $page], ["page.php:4:Dumped type: array{i: 'a'}"]],
			'only_tag' => [
				['a' => $tag . $write, 'page' => $page],
				['a.php:2:' . self::NotNeeded, "page.php:4:Dumped type: array{i: 'a'}"],
			],
			'before_the_header' => [
				['a' => $tag . "/** @var int \$b */\necho \$b;\n"],
				['a.php:2:' . self::NotNeeded, 'page.php:2:Variable $b of included file src/before_the_header/a.php is not defined.'],
			],
			'in_the_header' => [
				[
					'a' => "/**\n * @var int \$b\n * @orisai-spaghetti-var-clobbered \$i\n */\n" . $write . "echo \$b;\n",
					'page' => "\$b = 1;\n" . $page,
				],
				[
					'a.php:4:' . self::NotNeeded,
					'page.php:4:Variable $i read after the include is overwritten by included file src/in_the_header/a.php,'
						. ' which does not declare it as an output.',
					"page.php:5:Dumped type: array{i: 'a'}",
				],
			],
			'without_variable' => [
				['a' => "echo 1;\n/** @orisai-spaghetti-var-clobbered */\necho 2;\n"],
				['a.php:3:' . self::NotNeeded],
			],
			'not_included' => [['a' => "echo 1;\n", 'c' => $tag . "echo 1;\n"], ['c.php:2:' . self::NotNeeded]],
		]);
	}

}
