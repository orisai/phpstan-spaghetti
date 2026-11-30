<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Seam\Effects;

use PHPStan\Parser\Parser;
use PHPStan\Testing\PHPStanTestCase;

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
		yield 'foreach destructuring' => ['foreach ($x as list($a, list($b, $c[$i]))) {} foreach ($y as [$d, [$e]]) {}'];
		yield 'reference into an offset with an assignment' => ['$a[$c = 1] = &$b;'];
		yield 'destructuring with offsets' => ['[$a[$i], [$b]] = $x;'];
		yield 'destructuring with keys' => ["list('k' => \$a, \$k2 => list(\$b)) = \$x;"];
		yield 'destructuring by reference' => ['[&$a, &$b[0]] = $x;'];
		yield 'destructuring nested twice' => ['[$a, [$b, $c]] = [[$d]] = $e;'];
		yield 'destructuring a repeated name' => ["[\$a,\n\$a] = \$x;"];
		yield 'destructuring a call result' => ['[$o->m()->p] = $x;'];
		yield 'destructuring with a closure' => ['[$a[function () use ($z) { $y = 1; }]] = $x;'];
		yield 'destructuring with an arrow function' => ['[$a[fn ($p) => $q]] = $x;'];
		yield 'destructuring assigned again' => ['$x = [$a] = $y;'];
		yield 'an argument of an array literal' => ['f([$a, $b][0]); g([$c][0]->p);'];
		yield 'extract of an array literal' => ['extract([$a][0]);'];
		yield 'a qualified extract' => ['Foo\extract(); Bar\extract($a);'];
		yield 'a namespaced file' => ["namespace N;\nextract(\$a);\ncompact('a');"];
		yield 'parse_str arities' => ['parse_str(); parse_str(...$a, $b); parse_str(...); mb_parse_str(\'a\', $c);'];
		yield 'a qualified parse_str' => ["Foo\\parse_str('a');"];
		yield '$GLOBALS written' => [
			"\$GLOBALS['x'] = 1;\n\$GLOBALS['y']['z'] = 1;\n\$GLOBALS->p = 1;\n\$GLOBALS[] = 1;",
		];

		yield '$GLOBALS by a variable key' => ['$GLOBALS[$k] = 1;'];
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
		yield 'variable variables' => ['$$a = 1;'];
		yield 'reading a variable variable' => ['echo $$b;'];
		yield 'a variable variable by an expression' => ["\${'c'} = 1;"];
		yield 'a variable variable passed' => ['f($$d);'];
		yield 'eval' => ["eval('');"];
		yield 'includes' => ["include 'a.php'; \$x = include 'b.php'; (include 'c.php') . (include 'd.php');"];
		yield 'doc tags' => ["/** @var int \$a */\n\$b = 1;\n/** @var string \$c */\nfoo();\n\$x = [\n/** @var int \$d */\n1];"];
		yield 'functions and methods' => [
			"function f() { global \$a; return \$GLOBALS['b'] . \$GLOBALS[\$c]; }\nclass C { function m() { \$GLOBALS['d'] = 1; } }",
		];

		yield 'a function declaring global by name' => ['function f() { global $$a; }'];
		yield 'scope functions called by name' => [
			"assert('\$a');\ncall_user_func('extract', \$x);\ncall_user_func_array('\\compact', []);",
		];

		yield 'compact qualified and nested' => ["Foo\\compact('a');\n\\compact('b', ['c', ['d']]);"];
		yield 'calls of every kind' => ['$o->m($a)->n($b); new C($c); C::s($d); $f($e); $o?->m($g);'];
		yield 'references' => ['$a = &$b; $c = &$d->e; $f = &A::$g; $h = &f();'];
		yield '$this' => ['$this->x = 1; echo $this;'];
		yield 'guarded reads' => ["isset(\$a, \$b['k']); empty(\$c); \$d ?? 1;"];
		yield 'interpolation' => ['echo "$a {$b} ${c} $d->e $f[0]";'];
		yield 'places' => ['$a->b[0]->c = 1; $a::$b = 1; $a::$b[0] = 1; $a[$b][$c] = 1;'];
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

		yield 'a header' => ["/** @var int \$a */\n\$a[\$b] = 1;"];
		yield 'assignments a header may describe' => [
			"\$f[function () use (\$g) { \$h = 1; }] = 1;\n\$i .= 1;\n[\$c, \$d[\$e]] = \$x;\n\$j = &\$k[\$l];",
		];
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
	 * @return array<string>
	 */
	public static function getAdditionalConfigFiles(): array
	{
		return [__DIR__ . '/../../../../extension.neon'];
	}

}
