<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Seam\Effects;

use OriPhpstan\Spaghetti\Seam\Effects\FileVariables;
use OriPhpstan\Spaghetti\Seam\Effects\ReadVariables;
use PhpParser\ParserFactory;
use PhpParser\PhpVersion;
use PHPUnit\Framework\TestCase;
use function array_keys;
use function sort;

final class ReadVariablesSelectionTest extends TestCase
{

	/**
	 * @return iterable<string, array{string, list<string>|null}>
	 */
	public static function provideValues(): iterable
	{
		yield 'isset' => ['isset($a);', ['a']];
		yield 'empty' => ['empty($a);', ['a']];
		yield 'coalesce' => ['$a ?? 1;', ['a']];
		yield 'coalesce assignment' => ['$a ??= 1;', ['a']];
		yield 'compact of literal names' => ["compact('a', ['b', ['c']]);", ['a', 'b', 'c']];
		yield 'compact of a variable' => ['compact($a);', null];
		yield 'a qualified compact' => ["Foo\\compact('a');", []];
		yield 'a qualified extract' => ['Foo\\extract($a);', ['a']];
		yield 'compact of an unpacked array' => ['compact(...$a);', null];
		yield 'interpolation' => ["\"\$a {\$b} \${c} \$d->e \$f[0]\";\necho <<<TEXT\n\$g\nTEXT;", ['a', 'b', 'c', 'd', 'f', 'g']];
		yield 'unset' => ['unset($a, $b[0]);', ['b']];
		yield 'assignments' => ["\$a = 1;\n[\$b, [\$c]] = [];\nlist('k' => \$d) = [];\n\$e = &\$f;", ['f']];
		yield 'assignments reading the target' => ["\$a .= 'x';\n\$b[] = 1;\n\$c->p = 1;\n\$d++;", ['a', 'b', 'c', 'd']];
		yield 'read after an assignment' => ["\$a = 1;\necho \$a;", ['a']];
		yield 'by-reference argument' => ['sort($a);', ['a']];
		yield 'foreach' => ['foreach ($a as $k => [$v, $w]) {}', ['a']];
		yield 'catch' => ['try {} catch (Exception $e) {}', []];
		yield 'static and global at the top level' => ["static \$a;\nglobal \$b;", []];
		yield 'closure' => ['function ($p) use ($a, &$b) { return $c . $p; };', ['a', 'b']];
		yield 'closure with global' => ['function () { global $a; };', ['a']];
		yield 'arrow function' => ['fn ($p) => $a + $p;', ['a']];
		yield 'nested arrow function' => ['fn ($p) => fn ($q) => $a + $p + $q;', ['a']];
		yield 'function' => ["function f() {\n\$a = 1;\nglobal \$b;\nreturn \$GLOBALS['c'] . \$d;\n}", ['b', 'c']];
		yield 'function writing to $GLOBALS' => ["function f() {\n\$GLOBALS['a'] = 1;\n}", []];
		yield 'function reading $GLOBALS by a key' => ['function f($k) { return $GLOBALS[$k]; }', null];
		yield 'function reading by name' => ["function f(\$n) {\nextract([]);\nreturn \$\$n . compact('a');\n}", []];
		yield 'method' => ['class C { public function m() { global $a; return $b; } }', ['a']];
		yield 'top-level $GLOBALS' => ["\$GLOBALS['a'];", null];
		yield 'variable variable' => ['$$a;', null];
		yield 'extract' => ['extract([]);', null];
		yield 'call of a variable name' => ['$f($a);', ['a', 'f']];
		yield 'method call of a variable name' => ['$o->$m();', ['m', 'o']];
		yield 'call_user_func of a variable name' => ['call_user_func($f);', ['f']];
		yield 'array_map of extract' => ['array_map(\'extract\', $a);', ['a']];
		yield 'call_user_func of extract' => ["call_user_func('extract', []);", null];
		yield 'call_user_func_array of compact' => ["call_user_func_array('\\\\Compact', []);", null];
		yield 'assert of a string' => ['assert(\'$a = 1;\');', null];
		yield 'assert of an expression' => ['assert($a > 1);', ['a']];
		yield 'mb_parse_str of one argument' => ["mb_parse_str('a=1');", null];
		yield 'mb_parse_str of two arguments' => ['mb_parse_str(\'a=1\', $out);', ['out']];
		yield 'doc tag only' => ["/** @var int \$a */\necho 1;", []];
	}

	/**
	 * @param list<string>|null $expected
	 *
	 * @dataProvider provideValues
	 */
	public function testTheVariablesWhoseValueTheFileMayRead(string $code, ?array $expected): void
	{
		$visitor = self::visit($code);

		if ($expected === null) {
			self::assertTrue($visitor->valuesAll);

			return;
		}

		self::assertFalse($visitor->valuesAll);
		$values = array_keys($visitor->values);
		sort($values);
		self::assertSame($expected, $values);
	}

	/**
	 * @return iterable<string, array{string, int, list<string>|null}>
	 */
	public static function provideVersionedValues(): iterable
	{
		yield 'parse_str of one argument on PHP 7.4' => ['parse_str($s);', 70_400, null];
		yield 'parse_str of one argument on PHP 8.0' => ['parse_str($s);', 80_000, ['s']];
		yield 'mb_parse_str of one argument on PHP 8.4' => ['mb_parse_str($s);', 80_400, ['s']];
		yield 'assert of code on PHP 7.4' => ["assert('\$a > 0');", 70_400, null];
		yield 'assert of code on PHP 8.0' => ["assert('\$a > 0');", 80_000, []];
		yield 'call_user_func of compact, compiled as a direct call' => ["call_user_func('compact', 'b');", 80_400, ['b']];
		yield 'call_user_func of extract in a namespace on PHP 7.0' => ["namespace N;\ncall_user_func('extract', \$a);", 70_000, null];
		yield 'call_user_func of extract in a namespace on PHP 7.1' => ["namespace N;\ncall_user_func('extract', \$a);", 70_100, ['a']];
	}

	/**
	 * Since PHP 8.0 parse_str() of one argument is an error and assert() of a string evaluates no code; since PHP 7.1 a
	 * scope function called dynamically has no access to the variables.
	 *
	 * @param list<string>|null $expected
	 *
	 * @dataProvider provideVersionedValues
	 */
	public function testTheScopeFunctionsOfAnAnalysedPhpVersionReadAsPhpDoes(
		string $code,
		int $phpVersionId,
		?array $expected
	): void
	{
		$nodes = (new ParserFactory())->createForNewestSupportedVersion()->parse('<?php ' . $code);
		self::assertNotNull($nodes);
		$visitor = FileVariables::of($nodes, $phpVersionId)->read();

		if ($expected === null) {
			self::assertTrue($visitor->valuesAll);

			return;
		}

		self::assertFalse($visitor->valuesAll);
		$values = array_keys($visitor->values);
		sort($values);
		self::assertSame($expected, $values);
	}

	public function testCompactReadsItsNamesInSourceOrder(): void
	{
		$visitor = self::visit("compact('b', ['a', ['c']], 'd', 'b');");

		self::assertSame(['b', 'a', 'c', 'd'], array_keys($visitor->names));
		self::assertSame(['b', 'a', 'c', 'd'], array_keys($visitor->values));
	}

	public function testTheNamesForwardedAreWhatTheTopLevelMentions(): void
	{
		$visitor = self::visit("/** @var int \$a */\n\$b = 1;\ncompact('c');\necho \$d;\nfunction f() { global \$e; }");

		self::assertFalse($visitor->all);
		$names = array_keys($visitor->names);
		sort($names);
		self::assertSame(['a', 'b', 'c', 'd'], $names);
	}

	public function testPropertyHooksReadTheTopLevelByGlobalAndGlobals(): void
	{
		$visitor = self::visit(
			"class H { public int \$p { get { global \$g; return \$GLOBALS['h'] . \$x; } set => \$GLOBALS['i'] = \$value; } }\n"
			. "class P { public function __construct(public int \$q { set { \$this->q = \$GLOBALS['j']; } }) {} }",
			PhpVersion::fromComponents(8, 4),
		);

		self::assertFalse($visitor->valuesAll);
		$values = array_keys($visitor->values);
		sort($values);
		self::assertSame(['g', 'h', 'j'], $values);
	}

	private static function visit(string $code, ?PhpVersion $version = null): ReadVariables
	{
		$factory = new ParserFactory();
		$parser = $version !== null ? $factory->createForVersion($version) : $factory->createForHostVersion();
		$nodes = $parser->parse('<?php ' . $code);
		self::assertNotNull($nodes);

		return FileVariables::of($nodes)->read();
	}

}
