<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Integration;

use function sort;
use function sprintf;
use function str_replace;

/**
 * `@orisai-spaghetti-var-clobbered`: a variable the file uses for itself, of analysed files and of files outside.
 */
final class ClobberedVariableTest extends AnalysedDirectoryCase
{

	private const Outside = 'Included file lib/%s.php is outside the analysed paths: what it does is not followed.';

	public function testTheVariableIsNotToBeCountedOnAfterTheInclude(): void
	{
		$before = "\$i = 1;\n";
		$dump = "\\PHPStan\\dumpType(compact('i'));\n";
		$header = "/** @orisai-spaghetti-var-clobbered \$i a counter */\n";
		$loop = "for (\$i = 0; \$i < 5; \$i++) {\n}\n";
		$read = 'Variable $i read after the include is overwritten by included file %s, which declares it as clobbered.';
		$cases = [
			'written' => [$header . $loop, $before . '%s' . $dump, true],
			'written_sometimes' => [$header . "if (rand(0, 1) === 1) {\n\t\$i = 5;\n}\n", $before . '%s' . $dump, true],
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
			foreach (['src/' => '', 'lib/' => '../lib/'] as $directory => $path) {
				$prefix = $directory === 'src/' ? 'analysed_' : 'outside_';
				$this->write($directory . $name . '.php', $file);
				$this->write('src/' . $prefix . $name . '.php', sprintf($page, self::include($path . $name)));
				$line = $name === 'created' ? 2 : 3;
				$target = $directory . $name . '.php';
				if ($isRead) {
					$expected[] = $prefix . $name . '.php:' . $line . ':'
						. sprintf($name === 'created' ? str_replace('overwritten', 'defined', $read) : $read, $target);
					$expected[] = $prefix . $name . '.php:' . ($line + 1) . ':Dumped type: array{i?: mixed}';
				} elseif ($name === 'written_again') {
					$expected[] = $prefix . $name . '.php:5:Dumped type: array{i: 1}';
				}

				if ($directory === 'lib/') {
					$expected[] = $prefix . $name . '.php:' . $line . ':' . sprintf(self::Outside, $name);
				}
			}
		}

		sort($expected);
		$this->assertFindings($expected);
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

	public function testATagSayingNothingIsReported(): void
	{
		$this->assertCases([
			'unused' => [
				['a' => "/**\n * @var int \$b\n * @orisai-spaghetti-var-clobbered \$i\n */\necho \$b;\n", 'page' => "\$b = 1;\n" . self::include(
					'a',
				)],
				['a.php:4:Variable $i declared as clobbered by the file header is never written by the file or the files it includes.'],
			],
			'included' => [
				['a' => "/** @orisai-spaghetti-var-clobbered \$i */\n" . self::include('b'), 'b' => "\$i = 1;\n"],
				[],
			],
			'by_name' => [
				['a' => "/** @orisai-spaghetti-var-clobbered \$i */\nextract(\$_GET);\n"],
				[],
			],
			'output' => [
				['a' => "/**\n * @orisai-spaghetti-var-out int \$i\n * @orisai-spaghetti-var-clobbered \$i\n */\n\$i = 1;\n"],
				['a.php:4:Variable $i declared as clobbered by the file header is also an output.'],
			],
			'invalid' => [
				['a' => "/**\n * @orisai-spaghetti-var-clobbered int \$i\n * @orisai-spaghetti-var-clobbered\n */\n\$i = 1;\n"],
				[
					'a.php:3:PHPDoc tag @orisai-spaghetti-var-clobbered has invalid value (int $i): it needs a variable.',
					'a.php:4:PHPDoc tag @orisai-spaghetti-var-clobbered has invalid value (): it needs a variable.',
				],
			],
			'not_in_header' => [
				['a' => "echo 1;\n/** @orisai-spaghetti-var-clobbered \$i */\n\$i = 1;\n"],
				[
					'a.php:3:PHPDoc tag @orisai-spaghetti-var-clobbered is only read in the file\'s header doc block; here it is ignored.',
				],
			],
			'not_included' => [
				['a' => "echo 1;\n", 'c' => "/** @orisai-spaghetti-var-clobbered \$i */\necho 1;\n"],
				[],
			],
		]);
	}

}
