<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Seam\Effects;

use PhpParser\ParserFactory;
use PhpParser\PhpVersion;
use PHPStan\Parser\Parser;
use PHPStan\Testing\PHPStanTestCase;
use Tests\OriPhpstan\Spaghetti\Extension;

// Constructs the corpus of the differential test lacks, where the selections still answer as the visitors they replaced.
final class SelectionEdgeCaseTest extends PHPStanTestCase
{

	/**
	 * @return iterable<string, array{string}>
	 */
	public static function provideCode(): iterable
	{
		yield 'a read of the target first' => ['$a = $a + 1;'];
		yield 'foreach, value before key' => ['foreach ($x as $k => $v) {}'];
		yield 'foreach over lines' => ["foreach (\$x as \$k =>\n\$v) {}"];
		yield 'foreach into places' => ['foreach ($x as $k[\'a\'] => $v->p) {}'];
		yield 'reference into an offset with an assignment' => ['$a[$c = 1] = &$b;'];
		yield 'destructuring by reference' => ['[&$a, &$b[0]] = $x;'];
		yield 'destructuring nested twice' => ['[$a, [$b, $c]] = [[$d]] = $e;'];
		yield 'destructuring a repeated name' => ["[\$a,\n\$a] = \$x;"];
		yield 'destructuring assigned again' => ['$x = [$a] = $y;'];
		yield 'extract of an array literal' => ['extract([$a][0]);'];
		yield 'a namespaced file' => ["namespace N;\nextract(\$a);\ncompact('a');"];
		yield 'parse_str arities' => ['parse_str(...$a, $b); mb_parse_str(\'a\', $c);'];
		yield '$GLOBALS written' => [
			"\$GLOBALS['x'] = 1;\n\$GLOBALS['y']['z'] = 1;\n\$GLOBALS->p = 1;\n\$GLOBALS[] = 1;",
		];

		yield '$GLOBALS passed and referenced' => [
			"f(\$GLOBALS['a']);\nf(\$GLOBALS['b'][0]);\nunset(\$GLOBALS['c']);\n\$r = &\$GLOBALS['d'];\n\$s = [&\$GLOBALS['e']];",
		];

		yield 'array items by reference' => ['$x = [&$a, $c = 1, &$b[0], &f()];'];
		yield 'unset of everything' => ['unset($a, $b[0], A::$c, $d->e()->f, $$g);'];
		yield 'global and static' => ['global $a, $$b; static $c = 1, $d;'];
		yield 'catch' => ['try {} catch (E $e) {} catch (F) {}'];
		yield 'operators' => ["\$a ??= 1; \$b .= 'x'; \$c++; --\$d; \$e['k'] ??= 1; \$f->g++;"];
		yield 'closures and arrow functions' => [
			'function () use ($a, &$b) {}; fn ($p) => $q + $p; fn ($p) => fn ($r) => $p + $r + $s;',
		];

		yield 'an arrow function writing' => ['$x = fn () => $a = 1;'];
		yield 'a closure in an arrow function' => ['fn ($p) => function () use ($p, &$q) { return $r; };'];
		yield 'reading a variable variable' => ['echo $$b;'];
		yield 'a variable variable by an expression' => ["\${'c'} = 1;"];
		yield 'a variable variable passed' => ['f($$d);'];
		yield 'eval' => ["eval('');"];
		yield 'includes' => ["include 'a.php'; \$x = include 'b.php'; (include 'c.php') . (include 'd.php');"];
		yield 'doc tags' => ["/** @var int \$a */\n\$b = 1;\n/** @var string \$c */\nfoo();\n\$x = /** @var int \$d */ f();"];
		yield 'functions and methods' => [
			"function f() { global \$a; return \$GLOBALS['b'] . \$GLOBALS[\$c]; }\nclass C { function m() { \$GLOBALS['d'] = 1; } }",
		];

		yield 'a function declaring global by name' => ['function f() { global $$a; }'];

		yield 'calls of every kind' => ['$o->m($a)->n($b); new C($c); C::s($d); $f($e); $o?->m($g);'];
		yield 'references' => ['$a = &$b; $c = &$d->e; $f = &A::$g; $h = &f();'];
		yield '$this' => ['$this->x = 1; echo $this;'];
		yield 'guarded reads' => ["isset(\$a, \$b['k']); empty(\$c); \$d ?? 1;"];
		yield 'interpolation' => ['echo "$a {$b} ${c} $d->e $f[0]";'];
		yield 'an anonymous class' => ['new class ($a) { function m() { $b; } };'];
		yield 'first-class callables' => ['compact(...); extract(...); get_defined_vars();'];
		yield 'an unpacked argument and a named one' => ['f(...$args); f(a: $x);'];
		yield 'a static arrow function' => ['static fn () => $a;'];
		yield 'switch and match' => ['switch ($a) { case $b: $c = 1; } match ($d) { $e => $f = 1 };'];
		yield 'for' => ['for ($i = 0; $i < 3; $i++) {}'];
		yield 'while with a destructuring' => ['while (list($k, $v) = each($a)) {}'];
		yield 'lines of one name' => ["\$a = 1;\n\$a = 2;\n\$a++;"];
		yield 'alternative syntax' => ["if (\$x):\n\$y = 1;\nendif;"];
		yield 'goto' => ['goto a; a: $x = 1;'];
		yield 'heredoc and shell' => ["\$x = <<<EOT\n\$a\nEOT;\n\$y = `ls \$b`;"];
		yield 'a chain of calls' => ['$o->a($x)->b($y)->c($o[0]);'];
		yield 'namespaces with doc tags' => [
			"/** @var int \$z */\nnamespace A { \$x = 1; }\nnamespace B { /** @var int \$w */ \$y = &\$x; }",
		];

		yield 'doc tags on a closure use and a static variable' => [
			'function () use (/** @var int $u */ $z) {}; static /** @var int $s */ $s;',
		];

		yield '$GLOBALS in a function, every way' => [
			"function f() {\n\$GLOBALS[1]; \$GLOBALS->p = 1; \$GLOBALS[] = 1; \$GLOBALS['k'] = &\$x; \$GLOBALS['j']['i'] = 1;\n"
			. "\$GLOBALS['a'] = 1; \$GLOBALS['b'] .= 1; [\$GLOBALS['c']] = [1]; unset(\$GLOBALS['d']); isset(\$GLOBALS['e']);\n"
			. "f(\$GLOBALS['g']); \$GLOBALS['h']->p = 1; \$GLOBALS['i']->m(); f(\$GLOBALS);\n}",
		];

		yield 'global by name in a function' => ['function f() { global $$x; }'];
		yield 'global in a closure in an arrow function' => ['fn () => function () { global $a; };'];
		yield 'an arrow function in a function' => ["function f() { return fn () => \$GLOBALS['q'] . \$GLOBALS[\$k]; }"];
		yield 'nested declarations' => [
			"class A { function m() { return new class { function n() { global \$n; return \$GLOBALS['o']; } }; } }\n"
			. 'function f() { function g() { global $g; } } enum E { case A; function m() { global $e; } }',
		];

		yield 'compact of a repeated name' => ["compact('a', 'b', 'a');"];
		yield 'scope functions in an arrow function' => ["fn () => compact('a') + \$GLOBALS['x'];"];
		yield 'a doc tag on an argument' => ['f(/** @var int $a */ $x);'];
		yield 'a doc tag on a match arm' => ['$y = match (1) { /** @var int $b */ 1 => 2 };'];
		yield 'a doc tag on an arrow function\'s parameter' => ['fn (/** @var int $c */ $p) => 1;'];
		yield 'a doc tag on an array item' => ["\$x = [\n/** @var int \$d */\n1];"];
	}

	/**
	 * @return iterable<string, array{string}>
	 */
	public static function provideCorrected(): iterable
	{
		yield 'parse_str of no argument' => ['parse_str();'];
		yield 'parse_str as a first-class callable' => ['parse_str(...);'];
		yield 'a qualified extract' => ['Bar\extract($a);'];
		yield 'a qualified scope function with an argument' => ["Foo\\compact('a', \$x);\nBar\\parse_str(\$s);"];
		yield 'a qualified extract without an argument' => ['Foo\extract();'];
		yield 'a qualified parse_str of a literal' => ["Foo\\parse_str('a');"];
		yield 'a qualified compact of a literal' => ["Foo\\compact('a');"];
		yield 'a qualified extract of a call' => ['Foo\extract(f($a));'];
		yield 'qualified scope functions in an arrow function' => ["fn () => Foo\\compact('b') + Foo\\extract();"];
		yield 'compact fully qualified and nested' => ["\\compact('b', ['c', ['d']]);"];
		yield 'scope functions called by name' => [
			"assert('\$a');\ncall_user_func('extract', \$x);\ncall_user_func_array('\\compact', []);",
		];

		yield 'scope functions called by a literal name' => [
			"call_user_func('assert', '\$a');\ncall_user_func('compact', 'x');\ncall_user_func_array('\\\\compact', \$n);",
		];

		yield 'call_user_func in a namespace' => ["namespace N;\n\\call_user_func('extract', \$a);\ncall_user_func('extract', \$b);"];
		yield 'call_user_func of compact' => ["call_user_func('compact');"];
		yield 'call_user_func of assert of no code' => ["call_user_func('assert', 1);"];
		yield 'call_user_func_array of compact' => ["call_user_func_array('compact', []);"];
		yield 'an argument of an array literal' => ['f([$a, $b][0]); g([$c][0]->p);'];
		yield 'closures in written places and literal arguments' => [
			"[\$a, [\$b, \$c[fn() => \$d]]] = \$e;\nforeach (\$x as [\$f, \$g[function () { \$h; }]]) {}\n"
			. 'f([function () use ($q) { $w = 1; }][0]); f([fn ($z) => $y][0]); f(fn () => [$v][0]);',
		];

		yield 'literal arguments unpacked and nested' => ['f(...[$a][0]); g([$c][0], [$d, $e][1]->p);'];
		yield 'foreach destructuring' => ['foreach ($x as list($a, list($b, $c[$i]))) {} foreach ($y as [$d, [$e]]) {}'];
		yield 'destructuring with offsets' => ['[$a[$i], [$b]] = $x;'];
		yield 'destructuring with keys' => ["list('k' => \$a, \$k2 => list(\$b)) = \$x;"];
		yield 'destructuring a call result' => ['[$o->m()->p] = $x;'];
		yield 'destructuring with a closure' => ['[$a[function () use ($z) { $y = 1; }]] = $x;'];
		yield 'destructuring with an arrow function' => ['[$a[fn ($p) => $q]] = $x;'];
		yield 'assignments a header may describe' => [
			"\$f[function () use (\$g) { \$h = 1; }] = 1;\n\$i .= 1;\n[\$c, \$d[\$e]] = \$x;\n\$j = &\$k[\$l];",
		];

		yield 'an anonymous class in a destructuring target' => ['[$a[new class { function m() { $z = 1; } }]] = $x;'];
		yield 'destructuring places no local holds' => ['[$o->m()->p, C::$q] = $x; foreach ($x as [$o->n()->p]) {}'];
		yield 'variable variables' => ['$$a = 1;'];
		yield 'places' => ['$a->b[0]->c = 1; $a::$b = 1; $a::$b[0] = 1; $a[$b][$c] = 1;'];
		yield '$GLOBALS by a variable key' => ['$GLOBALS[$k] = 1;'];
		yield 'a header' => ["/** @var int \$a */\n\$a[\$b] = 1;"];
	}

	/**
	 * @dataProvider provideCode
	 */
	public function testTheSelectionsAnswerAsTheVisitorsTheyReplaced(string $code): void
	{
		$result = new ComparisonResult();
		$parser = self::getContainer()->getService('currentPhpVersionRichParser');
		self::assertInstanceOf(Parser::class, $parser);
		SelectionComparison::compareNodes('code', $parser->parseString("<?php\n" . $code), $result);

		self::assertSame([], $result->differences);
	}

	/**
	 * A qualified `Foo\extract()`, `Foo\compact()`, `Foo\parse_str()` is a user function: no access to the variables
	 * (the visitors judged it by the last segment of its name); `parse_str()` of no argument and `parse_str(...)`, which
	 * calls nothing, reach no variable; compact() reads its names in source order (the visitors took nested arrays last
	 * literal first); `call_user_func()` of a scope function's literal name is the direct call where PHP compiles it so
	 * (`assert` of no code reads nothing, `compact` its names), a dynamic call (in a namespace, a name with a leading
	 * backslash) reaches the variables only below PHP 7.1 (the visitors read everything for each); an array literal
	 * passed to a call is a temporary, nothing it mentions is written (the visitors wrote every variable in it); a
	 * destructuring target writes what it writes, not the offsets and keys it reads nor what a closure, an arrow
	 * function or an anonymous class in it mentions (the visitors wrote every variable the target mentions); an
	 * assignment assigns what its target writes, not an offset, a variable variable's name or a class name it reads.
	 *
	 * @dataProvider provideCorrected
	 */
	public function testTheSelectionsCorrectWhatTheVisitorsAnsweredWrong(string $code): void
	{
		$result = new ComparisonResult();
		$parser = self::getContainer()->getService('currentPhpVersionRichParser');
		self::assertInstanceOf(Parser::class, $parser);
		SelectionComparison::compareNodes('code', $parser->parseString("<?php\n" . $code), $result);

		self::assertNotSame([], $result->differences);
	}

	public function testPropertyHooksAreReadAsTheVisitorsReadThem(): void
	{
		$result = new ComparisonResult();
		$nodes = (new ParserFactory())->createForVersion(PhpVersion::fromComponents(8, 4))->parse(
			"<?php\nclass H { public int \$p { get { global \$g; return \$GLOBALS['h']; } set => \$GLOBALS['i'] = \$value; } }\n"
			. "class P { public function __construct(public int \$q { set { \$this->q = \$GLOBALS['j']; } }) {} }",
		);
		self::assertNotNull($nodes);
		SelectionComparison::compareNodes('code', $nodes, $result);

		self::assertSame([], $result->differences);
	}

	/**
	 * @return array<string>
	 */
	public static function getAdditionalConfigFiles(): array
	{
		return Extension::configs();
	}

}
