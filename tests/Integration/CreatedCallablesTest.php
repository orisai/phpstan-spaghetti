<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Integration;

use function file_put_contents;
use const FILE_APPEND;

/**
 * A callable created from a function (`f(...)`, `f(1, ?)`) is no call of it.
 */
final class CreatedCallablesTest extends AnalysedDirectoryCase
{

	private const Unused = 'a.php:2:Variable $x declared by the file header is never read by the file or the files it includes.';

	public function testCreatingACallableReadsWritesAndIncludesNothing(): void
	{
		file_put_contents($this->directory . '/phpstan.neon', "\tphpVersion: 80600\n", FILE_APPEND);
		$this->write(
			'src/functions.php',
			"function sets(int \$a, int \$b): void\n{\n\tglobal \$y;\n\t\$y = \$a + \$b;\n}\n",
		);
		$file = static fn (string $code): array => [
			'page' => "\$x = 1;\n" . self::include('a'),
			'a' => "/** @var int \$x */\n" . $code,
		];
		$this->assertCases([
			'extract' => [$file("\$f = extract(...);\n"), [self::Unused]],
			'extractApplied' => [$file("\$f = extract(?);\n"), [self::Unused]],
			'extractFlags' => [$file("\$f = extract([], ?);\n"), [self::Unused]],
			'compact' => [$file("\$f = compact(...);\n"), [self::Unused]],
			'compactApplied' => [$file("\$f = compact('x', ?);\n"), [self::Unused]],
			'definedVars' => [$file("\$f = get_defined_vars(...);\n"), [self::Unused]],
			'statement' => [$file("sets(1, ?);\nsets(?, \$x);\n"), []],
			'path' => [
				$file("include dirname(?) . '/b.php';\n") + ['b' => "echo 1;\n"],
				[
					'a.php:3:Path of the included file cannot be resolved to specific files.',
					'a.php:2:Variable $x declared by the file header is not read by the known code, but an include in '
						. 'src/path/a.php cannot be resolved to a file, which may read it.',
				],
			],
		]);
	}

}
