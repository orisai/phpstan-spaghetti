<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Integration;

use function file_put_contents;

/**
 * Names, strings and paths that are not valid UTF-8, as in sources of an older encoding, give the same findings with
 * any number of processes, first run or warm.
 */
final class SentTextTest extends AnalysedDirectoryCase
{

	private const Outside = ' is outside the analysed paths: what it does is not followed.';

	private const Expected = 'declared as output by the file header expects ';

	/**
	 * @return iterable<string, array{array<string, string>, list<string>}>
	 */
	public static function provideFindings(): iterable
	{
		$type = "'a', 'a\\xE8' given at the end of the file, written ";

		yield 'the type a file assigns' => [
			['a.php' => "/** @orisai-spaghetti-var-out 'a' \$x */\n\$x = 'a\xE8';\necho 1;\n"],
			['a.php:3:Variable $x ' . self::Expected . $type . 'here.'],
		];

		yield 'the type an included file assigns' => [
			[
				'a.php' => "/** @orisai-spaghetti-var-out 'a' \$x */\ninclude __DIR__ . '/b.php';\necho 1;\n",
				'b.php' => "\$x = 'a\xE8';\n",
			],
			['a.php:3:Variable $x ' . self::Expected . $type . 'by included file src/b.php.'],
		];

		yield 'two names differing in the byte' => [
			[
				'a.php' => "/**\n * @orisai-spaghetti-var-out int \$x\n * @orisai-spaghetti-var-out int \$x\xE8\n */\n"
					. "\$x = 1;\n\$x\xE8 = 'text';\necho 1;\n",
			],
			['a.php:7:Variable $x\xE8 ' . self::Expected . 'int, string given at the end of the file, written here.'],
		];

		yield 'the class a try catches' => [
			[
				'a.php' => "/** @orisai-spaghetti-var-out int \$x */\ntry {\n\tif (rand(0, 1) === 1) {\n\t\tthrow new F\xE8();\n\t}\n"
					. "} catch (E\xE8 \$e) {\n}\n\$x = 1;\n",
				'b.php' => "class E\xE8 extends \\Exception {}\nclass F\xE8 extends E\xE8 {}\n",
			],
			[],
		];

		yield 'an included path' => [
			['a.php' => "include __DIR__ . '/no\xE8.php';\ninclude __DIR__ . '/../lib/a\xE8.php';\n"],
			[
				'a.php:2:Included file no\xE8.php does not exist.',
				'a.php:3:Included file lib/a\xE8.php' . self::Outside,
			],
		];
	}

	/**
	 * @param array<string, string> $files
	 * @param list<string> $expected
	 *
	 * @dataProvider provideFindings
	 */
	public function testTheFindingsAreTheSameFromWorkersAndTheMainProcess(array $files, array $expected): void
	{
		$includes = '';
		foreach ($files as $file => $code) {
			file_put_contents($this->directory . '/src/' . $file, "<?php\n" . $code);
			$includes .= "include __DIR__ . '/" . $file . "';\n";
		}

		file_put_contents($this->directory . '/src/page.php', "<?php\n" . $includes . "echo \$x ?? null;\n");
		file_put_contents(
			$this->directory . "/lib/a\xE8.php",
			"<?php\n/** @orisai-spaghetti-var-out int \$x */\n\$x = 1;\n",
		);

		$this->assertFindings($expected);
	}

	public function testAnEditOfAFileWhosePathDiffersFromAnotherInTheByteIsSeen(): void
	{
		$header = static fn (string $type): string => "<?php\n/** @orisai-spaghetti-var-out " . $type . " \$x */\n\$x = 1;\n";
		file_put_contents($this->directory . '/lib/a.php', $header('int'));
		file_put_contents($this->directory . "/lib/a\xE8.php", $header('int'));
		file_put_contents(
			$this->directory . '/src/a.php',
			"<?php\ninclude __DIR__ . '/../lib/a.php';\ninclude __DIR__ . '/../lib/a\xE8.php';\n\\PHPStan\\dumpType(\$x);\n",
		);
		self::assertContains('a.php:4:Dumped type: int', $this->findings([]));

		file_put_contents($this->directory . "/lib/a\xE8.php", $header('string'));

		self::assertContains('a.php:4:Dumped type: string', $this->findings([]));
	}

}
