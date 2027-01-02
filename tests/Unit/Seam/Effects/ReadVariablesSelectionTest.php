<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Seam\Effects;

use OriPhpstan\Spaghetti\Seam\Effects\FileVariables;
use OriPhpstan\Spaghetti\Seam\Effects\ReadVariables;
use PhpParser\ParserFactory;
use PhpParser\PhpVersion;
use PHPUnit\Framework\TestCase;
use function array_keys;
use function sort;
use function strcspn;
use function strpos;
use function strrpos;
use function substr;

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
		yield 'read after an assignment' => ["\$a = 1;\necho \$a;", []];
		yield 'by-reference argument' => ['sort($a);', ['a']];
		yield 'foreach' => ['foreach ($a as $k => [$v, $w]) {}', ['a']];
		yield 'catch' => ['try {} catch (Exception $e) {}', []];
		yield 'static and global at the top level' => ["static \$a;\nglobal \$b;", []];
		yield 'closure' => ['function ($p) use ($a, &$b) { return $c . $p; };', ['a', 'b']];
		yield 'closure with global' => ['function () { global $a; };', ['a']];
		yield 'arrow function' => ['fn ($p) => $a + $p;', ['a']];
		yield 'compact in an arrow function' => ["fn (\$a) => compact('a', 'b') + [\$c];", ['c']];
		yield 'call_user_func of compact in an arrow function' => ["fn () => call_user_func('compact', 'a');", []];
		yield 'nested arrow function' => ['fn ($p) => fn ($q) => $a + $p + $q;', ['a']];
		yield 'function' => ["function f() {\n\$a = 1;\nglobal \$b;\nreturn \$GLOBALS['c'] . \$d;\n}", ['b', 'c']];
		yield 'function writing to $GLOBALS' => ["function f() {\n\$GLOBALS['a'] = 1;\n}", []];
		yield 'function reading $GLOBALS by a key' => ['function f($k) { return $GLOBALS[$k]; }', null];
		yield 'function reading by name' => ["function f(\$n) {\nextract([]);\nreturn \$\$n . compact('a');\n}", []];
		yield 'method' => ['class C { public function m() { global $a; return $b; } }', ['a']];
		yield 'top-level $GLOBALS' => ["\$GLOBALS['a'];\n\$GLOBALS['b'] = 1;\n\$GLOBALS['c']['d'] = 1;", ['a', 'c']];
		yield 'top-level $GLOBALS of any key' => ['$GLOBALS[$a];', null];
		yield 'variable variable' => ['$$a;', null];
		yield 'extract' => ['extract([]);', []];
		yield 'extract with flags' => ['extract([], EXTR_SKIP);', null];
		yield 'call_user_func of extract with flags' => ["call_user_func('extract', [], EXTR_SKIP);", null];
		yield 'call_user_func_array of extract' => ["call_user_func_array('extract', \$a);", null];
		yield 'call of a variable name' => ['$f($a);', ['a', 'f']];
		yield 'method call of a variable name' => ['$o->$m();', ['m', 'o']];
		yield 'call_user_func of a variable name' => ['call_user_func($f);', ['f']];
		yield 'array_map of extract' => ['array_map(\'extract\', $a);', ['a']];
		yield 'call_user_func of extract' => ["call_user_func('extract', []);", []];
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
			self::assertNotSame([], $visitor->dynamicReads);

			return;
		}

		self::assertSame([], $visitor->dynamicReads);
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
		yield 'call_user_func of extract with flags in a namespace on PHP 7.0' => [
			"namespace N;\ncall_user_func('extract', \$a, 1);",
			70_000,
			null,
		];

		yield 'call_user_func of extract in a namespace on PHP 7.0' => ["namespace N;\ncall_user_func('extract', \$a);", 70_000, ['a']];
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
			self::assertNotSame([], $visitor->dynamicReads);

			return;
		}

		self::assertSame([], $visitor->dynamicReads);
		$values = array_keys($visitor->values);
		sort($values);
		self::assertSame($expected, $values);
	}

	/**
	 * @return iterable<string, array{string, list<string>|null, list<string>|null}>
	 */
	public static function provideAssignedFirst(): iterable
	{
		yield 'assigned, then read' => ["\$x = 1;\necho \$x;", [], []];
		yield 'assigned, then read in a branch' => ["\$x = 1;\nif (\$c) {\necho \$x;\n}", ['c'], ['c']];
		yield 'assigned in both branches' => ["if (\$c) {\n\$x = 1;\n} else {\n\$x = 2;\n}\necho \$x;", ['c'], ['c']];
		yield 'destructured' => ["[\$x, \$y] = f();\necho \$x . \$y;", [], []];
		yield 'captured after the assignment' => [
			"\$x = 1;\n\$f = fn () => \$x;\n\$g = function () use (\$x) {};",
			[],
			[],
		];

		yield 'guarded after the assignment' => ["\$x = 1;\necho isset(\$x) ? \$x : '';\necho \$x ?? '';", [], []];
		yield 'compacted after the assignment' => ["\$x = 1;\necho compact('x');", [], []];
		yield 'assigned in a try and its catch' => [
			"try {\n\$x = f();\n} catch (Exception \$e) {\n\$x = null;\n}\necho \$x;",
			['e'],
			[],
		];

		yield 'read after the assignment only before a return' => [
			"if (\$c) {\nreturn;\n}\n\$x = 1;\necho \$x;",
			['c', 'x'],
			['c'],
		];

		yield 'a foreach value read in the body' => ["foreach (\$rows as \$row) {\necho \$row;\n}", ['row', 'rows'], ['rows']];
		yield 'tagged before the assignment' => ["/** @var int \$x */\n\$x = 1;\necho \$x;", ['x'], []];
		yield 'read by a function through global' => ["\$x = 1;\nfunction f() { global \$x; }", [], ['x']];
		yield 'assigned in one branch' => ["if (\$c) {\n\$x = 1;\n}\necho \$x;", ['c', 'x'], ['c', 'x']];
		yield 'assigned in a loop' => ["while (\$c) {\n\$x = 1;\n}\necho \$x;", ['c', 'x'], ['c', 'x']];
		yield 'assigned in a foreach' => ["foreach (\$a as \$v) {\n\$x = 1;\n}\necho \$x;", ['a', 'v', 'x'], ['a', 'x']];
		yield 'read on the right side' => ["\$x = \$x + 1;\necho \$x;", ['x'], ['x']];
		yield 'read in the assigned expression' => ["\$x = f(\$x);\necho \$x;", ['x'], ['x']];
		yield 'concatenated' => ["\$x .= 'a';\necho \$x;", ['x'], ['x']];
		yield 'appended' => ["\$x[] = 1;\necho \$x;", ['x'], ['x']];
		yield 'incremented' => ["\$x++;\necho \$x;", ['x'], ['x']];
		yield 'coalesce-assigned' => ["\$x ??= 1;\necho \$x;", ['x'], ['x']];
		yield 'read before the assignment' => ["echo \$x;\n\$x = 1;\necho \$x;", ['x'], ['x']];
		yield 'guarded before the assignment' => ["echo isset(\$x);\n\$x = 1;", ['x'], ['x']];
		yield 'coalesced before the assignment' => ["echo \$x ?? 1;\n\$x = 1;", ['x'], ['x']];
		yield 'compacted before the assignment' => ["echo compact('x');\n\$x = 1;", ['x'], ['x']];
		yield 'passed by reference before the assignment' => ["sort(\$x);\n\$x = 1;\necho \$x;", ['x'], ['x']];
		yield 'bound by reference' => ["\$y = &\$x;\n\$x = 1;\necho \$x;", ['x', 'y'], ['x']];
		yield 'bound by reference after the assignment' => ["\$x = 1;\n\$y = &\$x;\necho \$x;", ['x', 'y'], ['x']];
		yield 'captured by reference before the assignment' => [
			"\$f = function () use (&\$x) {};\n\$x = 1;\necho \$x;",
			['x'],
			['x'],
		];

		yield 'captured before the assignment' => ["\$f = fn () => \$x;\n\$x = 1;\necho \$x;", ['x'], ['x']];
		yield 'captured by value before the assignment' => [
			"\$f = function () use (\$x) {};\n\$x = 1;\necho \$x;",
			['x'],
			['x'],
		];

		yield 'global at the top level' => ["global \$x;\n\$x = 1;\necho \$x;", ['x'], ['x']];
		yield 'static at the top level' => ["static \$x;\n\$x = 1;\necho \$x;", ['x'], ['x']];
		yield 'a call before the assignment in a try' => [
			"try {\nf();\n\$x = 1;\n} catch (Exception \$e) {\n}\necho \$x;",
			['e', 'x'],
			['x'],
		];

		yield 'an assignment that may throw first' => [
			"try {\n\$x = f();\n} catch (Exception \$e) {\n}\necho \$x;",
			['e', 'x'],
			['x'],
		];

		yield 'read after unset' => ["unset(\$x);\necho \$x;", ['x'], ['x']];
		yield 'read after an assignment and unset' => ["\$x = 1;\nunset(\$x);\necho \$x ?? 1;", ['x'], ['x']];
		yield 'assigned after unset' => ["unset(\$x);\n\$x = 1;\necho \$x;", [], []];
		yield 'goto' => ["goto a;\na:\n\$x = 1;\necho \$x;", ['x'], ['x']];
		yield 'extract before the assignment' => ["extract(\$a);\n\$x = 1;\necho \$x;", null, null];
		yield 'a variable variable' => ["\$\$n = 1;\n\$x = 1;\necho \$x;", null, null];
		yield 'eval' => ["eval('');\n\$x = 1;\necho \$x;", null, null];
	}

	/**
	 * A name the top level assigns on every path before reading it is no value read; it is not forwarded either when it
	 * is also assigned on every path to the end and to each return.
	 *
	 * @param list<string>|null $forwarded
	 * @param list<string>|null $values
	 *
	 * @dataProvider provideAssignedFirst
	 */
	public function testANameAssignedOnEveryPathBeforeItIsReadIsNotRead(
		string $code,
		?array $forwarded,
		?array $values
	): void
	{
		$visitor = self::visit($code);

		if ($forwarded === null || $values === null) {
			self::assertTrue($visitor->all);

			return;
		}

		self::assertFalse($visitor->all);
		self::assertSame([], $visitor->dynamicReads);
		$names = array_keys($visitor->forwarded);
		sort($names);
		self::assertSame($forwarded, $names);
		$read = array_keys($visitor->values);
		sort($read);
		self::assertSame($values, $read);
	}

	public function testTheNamesAssignedBeforeEachIncludeAreTheOnesItsTargetsCannotReadFromTheIncluder(): void
	{
		$code = "\$a = 1;\nif (\$c) {\n\$b = 1;\n}\ninclude 'x.php';\n\$d = 1;\nwhile (\$c) {\ninclude 'y.php';\n\$e = 1;\n}\n"
			. "include 'z.php';\nfunction f() { include 'w.php'; }";
		$visitor = self::visit($code);

		$assigned = [];
		foreach ($visitor->assignedBefore as $position => $names) {
			$names = array_keys($names);
			sort($names);
			$assigned[$position] = $names;
		}

		self::assertSame([
			(int) strpos('<?php ' . $code, "include 'x.php'") => ['a'],
			(int) strpos('<?php ' . $code, "include 'y.php'") => ['a', 'd'],
			(int) strpos('<?php ' . $code, "include 'z.php'") => ['a', 'd'],
		], $assigned);
	}

	/**
	 * @return iterable<string, array{string, list<string>}>
	 */
	public static function provideReadFirst(): iterable
	{
		yield 'the right side before the target' => ['$count = $count + 1;', ['count']];
		yield 'assigned before the read' => ['$fresh = 1; $fresh = $fresh + 1;', []];
		yield 'unset before the read' => ["unset(\$a);\necho \$a . \$b;", ['b']];
		yield 'a write in a branch' => ['if ($c) { $x = 1; } echo $x;', ['c', 'x']];
		yield 'a write on every branch' => ['if ($c) { $x = 1; } else { $x = 2; } echo $x;', ['c']];
		yield 'a foreach that may not iterate' => ['foreach ([] as $x) {} echo $x;', ['x']];
		yield 'a catch that may not run' => ['try { f(); } catch (E $x) {} echo $x;', ['x']];
		yield 'a loop that may not run' => ['while ($c) { $x = 1; } echo $x;', ['c', 'x']];
		yield 'a read before the write in a loop' => ['while ($c) { echo $x; $x = 1; }', ['c', 'x']];
		yield 'a closure\'s use' => ['$f = function () use ($x) {};', ['x']];
		yield 'an arrow function' => ['$f = fn () => $x;', ['x']];
		yield 'compact' => ["compact('x');", ['x']];
		yield 'after extract' => ['extract($a); echo $x;', ['a', 'x']];
		yield 'a function reading a global' => ['function f() { global $x; echo $x; } f();', []];
		yield 'a read by name' => ['echo $$n;', ['n']];
	}

	/**
	 * @param list<string> $expected
	 *
	 * @dataProvider provideReadFirst
	 */
	public function testANameIsReadFirstWhereTheValueOnEntryMayReachARead(string $code, array $expected): void
	{
		$names = array_keys(self::visit($code)->readFirst);
		sort($names);

		self::assertSame($expected, $names);
	}

	public function testAReadNoValuePassedReachesIsTheFilesOwn(): void
	{
		$code = "echo \$passed;\nunset(\$cleared);\necho \$cleared;\nif (\$c) {\nunset(\$maybe);\n\$written = 1;\n}\n"
			. "echo \$maybe . \$written;\n\$defined = 1;\necho \$defined;\n\$f(\$argued);\necho \$argued;\n"
			. "\$f(\$through[0]);\necho \$through;\nextract(\$argued);\necho \$named;\n"
			. "unset(\$again);\n\$object->p = \$again;\necho \$object;";
		$source = '<?php ' . $code;
		$reads = [];
		foreach (self::visit($code)->readOrigins as $position => $origins) {
			if (!$origins['unset']) {
				continue;
			}

			$reads[] = substr($source, $position, strcspn($source, ' .;()[-', $position));
		}

		self::assertSame(['$cleared', '$again'], $reads);
	}

	public function testAReadAfterAWriteByNameMayBeDefinedByIt(): void
	{
		$code = "echo \$before;\nextract(\$from);\necho \$extracted;\n\$known = 1;\necho \$known;\ninclude 'a.php';";
		$source = '<?php ' . $code;
		$reads = [];
		foreach (self::visit($code)->readOrigins as $position => $origins) {
			if ($origins['byName'] === []) {
				continue;
			}

			$reads[] = substr($source, $position, strcspn($source, ' .;()[-', $position));
		}

		self::assertSame(['$extracted'], $reads);
	}

	public function testAWriteByNameTheAnalysedPhpDoesNotRunDefinesNothing(): void
	{
		$code = "parse_str(\$query);\necho \$x;";
		$position = (int) strrpos('<?php ' . $code, '$x');
		$below = self::visit($code, PhpVersion::fromComponents(7, 4), 70_400);
		$since = self::visit($code, PhpVersion::fromComponents(8, 4), 80_400);

		self::assertSame([6], $below->readOrigins[$position]['byName']);
		self::assertSame([], $since->readOrigins[$position]['byName']);
	}

	/**
	 * @return iterable<string, array{string, bool, int, int}>
	 */
	public static function provideOrigins(): iterable
	{
		yield 'nothing' => ['', false, 0, 0];
		yield 'an assignment' => ['$x = 1;', true, 0, 0];
		yield 'an offset' => ["\$x['a'] = 1;", true, 0, 0];
		yield 'an append' => ['$x[] = 1;', true, 0, 0];
		yield 'a property' => ['$x->p = 1;', false, 0, 0];
		yield 'a destructuring' => ['[$x] = f();', true, 0, 0];
		yield 'a reference to it' => ['$y = &$x;', true, 0, 0];
		yield 'static' => ['static $x;', true, 0, 0];
		yield 'a capture by reference' => ['$f = function () use (&$x) {};', true, 0, 0];
		yield 'a capture by value' => ['$f = function () use ($x) {};', false, 0, 0];
		yield 'an unset' => ['unset($x);', false, 0, 0];
		yield 'an argument' => ['$f($x);', false, 1, 0];
		yield 'an include' => ["include 'a.php';", false, 0, 1];
	}

	/**
	 * @dataProvider provideOrigins
	 */
	public function testWhatMayHaveDefinedAVariableOnSomePath(
		string $write,
		bool $defined,
		int $arguments,
		int $includes
	): void
	{
		$code = "if (\$c) {\n" . $write . "\n}\necho \$x;\ninclude 'last.php';\n\$z = function () use (&\$x) {};";
		$source = '<?php ' . $code;
		$variables = self::visit($code);
		$read = $variables->readOrigins[(int) strrpos($source, 'echo $x') + 5];

		self::assertSame($defined, $read['defined']);
		self::assertCount($arguments, $read['arguments']);
		self::assertCount($includes, $read['includes']);

		$before = $variables->includeOrigins[(int) strrpos($source, 'include')];
		self::assertSame($read, $variables->distinctOrigins[$before['x'] ?? $before['']]);
		$others = $variables->distinctOrigins[$before['']];
		self::assertFalse($others['defined']);
		self::assertCount($includes, $others['includes']);
	}

	/**
	 * @return iterable<string, array{string, list<string>|null}>
	 */
	public static function provideGlobals(): iterable
	{
		yield 'its own variables' => ['echo $a; $b = 1;', []];
		yield 'global' => ['global $a, $b; echo $c;', ['a', 'b']];
		yield 'GLOBALS' => ["echo \$GLOBALS['a']; \$GLOBALS['b'] = 1;", ['a']];
		yield 'a function it declares' => ['function f(): void { global $a; echo $a; }', ['a']];
		yield 'any of GLOBALS' => ['echo $GLOBALS[$a];', null];
		yield 'a global of any name' => ['global $$a;', null];
		yield 'the scope by name' => ['extract($a); var_dump(get_defined_vars());', []];
	}

	/**
	 * @param list<string>|null $expected
	 *
	 * @dataProvider provideGlobals
	 */
	public function testAFileRunInAFunctionReadsTheGlobalsItNames(string $code, ?array $expected): void
	{
		$visitor = self::visit($code);

		self::assertSame($expected === null, $visitor->dynamicGlobals !== []);
		self::assertSame($expected ?? [], array_keys($visitor->globals));
	}

	/**
	 * @return iterable<string, array{string, string, list<string>}>
	 */
	public static function provideDynamicReads(): iterable
	{
		yield 'a variable variable' => ["\necho \$a . \$\$b;", 'a variable variable', ['a', 'b']];
		yield 'compact' => ["\n\\Compact('a', \$b);", 'compact()', ['a', 'b']];
		yield 'get_defined_vars' => ["\nget_defined_vars();", 'get_defined_vars()', []];
		yield 'extract' => ["\nextract(\$a, EXTR_SKIP);", 'extract()', ['a']];
		yield 'call_user_func' => [
			"\ncall_user_func('compact', 'a', \$b);",
			'call_user_func()',
			['a', 'b'],
		];

		yield 'eval' => ["\neval(\$a);", 'eval', ['a']];
		yield '$GLOBALS' => ["\necho \$GLOBALS['a'], \$GLOBALS[\$b];", '$GLOBALS', ['a', 'b']];
		yield 'a function using $GLOBALS' => ["function f(\$p) {\nreturn \$GLOBALS[\$p]; }", '$GLOBALS', []];
		yield 'a function importing any global' => ["function f(\$p) {\nglobal \$\$p; }", 'a variable variable', []];
		yield 'an arrow function' => ["fn () =>\n\$GLOBALS['a'] . \$GLOBALS[\$b] . \$\$c;", '$GLOBALS', ['a', 'b', 'c']];
	}

	/**
	 * @param list<string> $expected the values known to be read beside
	 *
	 * @dataProvider provideDynamicReads
	 */
	public function testAReadByNameIsNamedBesideTheValuesKnownToBeRead(
		string $code,
		string $what,
		array $expected
	): void
	{
		$visitor = self::visit($code);

		$uses = [];
		foreach ($visitor->dynamicReads as $use) {
			$uses[] = $use['what'];
		}

		self::assertSame([$what], $uses);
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

		self::assertSame([], $visitor->dynamicReads);
		$values = array_keys($visitor->values);
		sort($values);
		self::assertSame(['g', 'h', 'j'], $values);
	}

	public function testACallableCreatedFromAFunctionOfTheScopeReadsNothing(): void
	{
		$visitor = self::visit(
			"extract(...); compact(...); get_defined_vars(...); extract(\$a, ?); extract(?); compact('b', ?);"
			. "call_user_func('extract', ?); assert('\$c', ?);",
			PhpVersion::fromComponents(8, 6),
		);

		self::assertFalse($visitor->all);
		self::assertSame([], $visitor->dynamicReads);
		self::assertSame(['a'], array_keys($visitor->values));
	}

	private static function visit(string $code, ?PhpVersion $version = null, ?int $phpVersionId = null): ReadVariables
	{
		$factory = new ParserFactory();
		$parser = $version !== null ? $factory->createForVersion($version) : $factory->createForHostVersion();
		$nodes = $parser->parse('<?php ' . $code);
		self::assertNotNull($nodes);

		return FileVariables::of($nodes, $phpVersionId)->read();
	}

}
