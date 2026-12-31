<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Integration;

use function sort;
use function str_replace;

/**
 * An include of a file without a header leaves the includer what the file's code in its place leaves it.
 */
final class IncludeInPlaceTest extends AnalysedDirectoryCase
{

	private const Sometimes = 'if (rand(0, 1) === 1) ';

	/** Per case the includer's code before, the code of the file and what is dumped after. */
	private const Cases = [
		'written' => ['$x = 1;', "\$x = 'text';", "array{x: 'text'}"],
		'sometimes written' => ['$x = 1;', self::Sometimes . "\$x = 'text';", "array{x: 1|'text'}"],
		'unset' => ['$x = 1;', 'unset($x);', 'array{x?: mixed}'],
		'sometimes unset' => ['$x = 1;', self::Sometimes . 'unset($x);', 'array{x?: mixed}'],
		'sometimes created' => ['', self::Sometimes . "\$x = 'text';", 'array{x?: mixed}'],
		'sometimes defined, written' => ['if (rand(0, 1) === 1) { $x = 1; }', "\$x = 'text';", "array{x: 'text'}"],
		'in a switch' => [
			'$x = 1;',
			"switch (rand(0, 2)) { case 0: \$x = 'a'; break; case 1: \$x = 2.0; }",
			"array{x: 1|2.0|'a'}",
		],
		'in a loop' => ['$x = 1;', 'foreach ($_GET as $v) { $x = 2.0; }', 'array{x: 1|2.0}'],
		'in a try' => [
			'$x = 1;',
			"try { \$x = 'a'; rmdir('a'); \$x = 2.0; } catch (Throwable \$e) { }",
			"array{x: 2.0|'a'}",
		],
		'by a closure' => ['$x = 1;', "\$f = function () use (&\$x) { \$x = 'text'; }; \$f();", "array{x: 1|'text'}"],
		'by a known name' => ['$x = 1;', "extract(['x' => 'text']);", "array{x: 'text'}"],
		'by a name not known, which PHPStan does not see' => ['$x = 1;', 'extract($_GET);', 'array{x: 1}'],
		'by $GLOBALS, which PHPStan does not see' => ['$x = 1;', "\$GLOBALS['x'] = 'text';", 'array{x: 1}'],
		'by a function, which PHPStan does not see' => [
			'$x = 1;',
			"function change%s(): void { global \$x; \$x = 'text'; } change%s();",
			'array{x: 1}',
		],
	];

	public function testWhatAFileDescribedByItsHeaderOverwrites(): void
	{
		$this->write('lib/writes.php', "/** @var int \$a */\n\$x = 'text';\necho \$a;\n");
		$this->write(
			'src/output.php',
			"/** @orisai-spaghetti-var-out int \$x */\n\$a = \$x = 1;\n" . self::include('../lib/writes'),
		);
		$this->write('src/page.php', self::include('output'));
		$this->write(
			'src/value.php',
			"\$a = 1;\n\$x = " . self::include('../lib/writes') . "\\PHPStan\\dumpType(compact('x'));\n",
		);
		$this->setLevel(9);
		$this->identifiers = 'orisai\.spaghetti\.header|phpstan\.dumpType';
		$this->assertFindings([
			'output.php:4:Variable $x declared as output by the file header expects int, mixed given at the end of the file,'
				. ' written by included file lib/writes.php.',
			'value.php:4:Dumped type: array{x: mixed}',
		]);
	}

	public function testTheVariablesAfterAnIncludeAreThoseAfterItsCode(): void
	{
		$expected = [];
		$number = 0;
		foreach (self::Cases as [$before, $code, $type]) {
			$number++;
			foreach (['place', 'analysed', 'outside'] as $kind) {
				$name = $kind . $number;
				$own = str_replace('%s', $name, $code) . "\n";
				if ($kind === 'analysed') {
					$this->write('src/part' . $number . '.php', $own);
					$own = self::include('part' . $number);
				} elseif ($kind === 'outside') {
					$this->write('lib/part' . $number . '.php', $own);
					$own = self::include('../lib/part' . $number);
				}

				$this->write('src/' . $name . '.php', $before . "\n" . $own . "\\PHPStan\\dumpType(compact('x'));\n");
				$expected[] = $name . '.php:4:Dumped type: ' . $type;
			}
		}

		sort($expected);
		$this->assertFindings($expected);
	}

}
