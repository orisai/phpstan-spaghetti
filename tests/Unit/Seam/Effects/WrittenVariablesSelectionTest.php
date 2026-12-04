<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Seam\Effects;

use OriPhpstan\Spaghetti\Seam\Effects\FileVariables;
use OriPhpstan\Spaghetti\Seam\Effects\WrittenVariables;
use PhpParser\ParserFactory;
use PHPUnit\Framework\TestCase;
use function array_keys;
use function sort;

final class WrittenVariablesSelectionTest extends TestCase
{

	/**
	 * @return iterable<string, array{string, list<string>|null}>
	 */
	public static function provideWrites(): iterable
	{
		yield 'isset' => ['isset($a);', []];
		yield 'empty' => ['empty($a);', []];
		yield 'coalesce' => ['$a ?? 1;', []];
		yield 'isset of an offset' => ["isset(\$a['k']);", []];
		yield 'compact' => ["compact('a');", []];
		yield 'read' => ['echo $a . $b->c . $d[0];', []];
		yield 'assignment' => ['$a = $b;', ['a']];
		yield 'assignment operator' => ["\$a .= 'x';", ['a']];
		yield 'coalesce assignment' => ['$a ??= 1;', ['a']];
		yield 'append' => ['$a[] = 1;', ['a']];
		yield 'offset' => ["\$a['k'] = 1;", ['a']];
		yield 'property' => ['$a->p = 1;', ['a']];
		yield 'destructuring' => ["[\$a, [\$b]] = [];\nlist('k' => \$c) = [];", ['a', 'b', 'c']];
		yield 'reference' => ['$a = &$b;', ['a', 'b']];
		yield 'increment' => ['$a++; --$b;', ['a', 'b']];
		yield 'by-reference argument' => ["preg_match('~a~', 'a', \$a);", ['a']];
		yield 'any argument' => ['f($a, $b[0], $c->d, [$e], ...$f);', ['a', 'b', 'c', 'f']];
		yield 'method and constructor arguments' => ['$o->m($a); new C($b); C::s($c);', ['a', 'b', 'c']];
		yield 'first-class callable' => ['f(...);', []];
		yield 'array item by reference' => ['$a = [&$b];', ['a', 'b']];
		yield 'global' => ['global $a;', ['a']];
		yield 'static' => ['static $a;', ['a']];
		yield 'foreach' => ['foreach ($a as $k => [$v, $w]) {}', ['k', 'v', 'w']];
		yield 'catch' => ['try {} catch (Exception $e) {}', ['e']];
		yield 'catch without a variable' => ['try {} catch (Exception) {}', []];
		yield 'unset' => ['unset($a, $b[0]);', ['a', 'b']];
		yield 'closure by reference' => ['function () use ($a, &$b) { $c = 1; };', ['b']];
		yield 'arrow function' => ['fn () => $a = 1;', []];
		yield 'function and class' => ['function f() { $a = 1; } class C { function m() { $b = 1; } }', []];
		yield '$GLOBALS by a literal key' => ["\$GLOBALS['a'] = 1;", ['a']];
		yield '$GLOBALS by another key' => ['$GLOBALS[$k] = 1;', null];
		yield 'variable variable' => ['$$a = 1;', null];
		yield 'reading a variable variable' => ['echo $$a;', []];
		yield 'extract' => ['extract([]);', null];
		yield 'a fully qualified extract' => ['\\extract([]);', null];
		yield 'extract in a namespace' => ["namespace N;\nextract([]);", null];
		yield 'a qualified extract' => ['Foo\\extract($a);', ['a']];
		yield 'a qualified parse_str' => ["Foo\\parse_str('a=1');", []];
		yield 'parse_str of one argument' => ["parse_str('a=1');", null];
		yield 'parse_str of two arguments' => ["parse_str('a=1', \$a);", ['a']];
		yield 'eval' => ["eval('');", null];
	}

	/**
	 * @param list<string>|null $expected
	 *
	 * @dataProvider provideWrites
	 */
	public function testTheVariablesTheFileMayWrite(string $code, ?array $expected): void
	{
		$mayWrite = self::visit($code)->mayWrite();

		if ($expected === null) {
			self::assertNull($mayWrite);

			return;
		}

		self::assertNotNull($mayWrite);
		$names = array_keys($mayWrite);
		sort($names);
		self::assertSame($expected, $names);
	}

	public function testParseStrOfOneArgumentWritesEveryVariableOnlyBelowPhp8(): void
	{
		$nodes = (new ParserFactory())->createForNewestSupportedVersion()->parse('<?php parse_str($s);');
		self::assertNotNull($nodes);

		self::assertNull(FileVariables::of($nodes, 70_400)->written()->mayWrite());
		self::assertSame(['s' => true], FileVariables::of($nodes, 80_000)->written()->mayWrite());
	}

	public function testAnArgumentMayBeWrittenButIsNoWrite(): void
	{
		$visitor = self::visit("\$a = 1;\npreg_match('~a~', 'a', \$b);\nf(\$c, \$a);");

		self::assertSame(['a' => true], $visitor->names);
		self::assertSame(['b' => true, 'c' => true, 'a' => true], $visitor->arguments);
	}

	public function testTheFirstMentionIsTheFirstInPhpsOrderOfEvaluation(): void
	{
		self::assertSame(['count' => true], self::visit('$count = $count + 1;')->readFirst());
		self::assertSame([], self::visit('$fresh = 1; $fresh = $fresh + 1;')->readFirst());
	}

	public function testUnsetReadsNothingFirst(): void
	{
		self::assertSame(['b' => true], self::visit("unset(\$a);\necho \$a . \$b;")->readFirst());
	}

	public function testTheUnsetVariables(): void
	{
		self::assertSame(['a' => true], self::visit('unset($a, $b[0]); $c = 1;')->unset);
	}

	private static function visit(string $code): WrittenVariables
	{
		$nodes = (new ParserFactory())->createForNewestSupportedVersion()->parse('<?php ' . $code);
		self::assertNotNull($nodes);

		return FileVariables::of($nodes)->written();
	}

}
