<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Rule;

use OriPhpstan\Spaghetti\Rule\HeaderVariableUnusedRule;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\OriPhpstan\Spaghetti\Extension;
use Tests\OriPhpstan\Spaghetti\Toolkit\TempDirectory;
use function array_map;
use function file_put_contents;
use function mkdir;
use function rmdir;
use function sprintf;
use function unlink;
use const PHP_VERSION_ID;

/**
 * @extends RuleTestCase<HeaderVariableUnusedRule>
 */
final class HeaderReadsExactRuleTest extends RuleTestCase
{

	private const Unused = '';

	private const Read = 'read';

	private string $directory;

	protected function setUp(): void
	{
		parent::setUp();
		$this->directory = TempDirectory::path('exact');
		mkdir($this->directory, 0777, true);
	}

	protected function tearDown(): void
	{
		foreach (['page', 'part'] as $name) {
			unlink($this->directory . '/' . $name . '.php');
		}

		rmdir($this->directory);
	}

	protected function getRule(): Rule
	{
		return self::getContainer()->getByType(HeaderVariableUnusedRule::class);
	}

	/**
	 * @dataProvider provideUses
	 */
	public function testAHeaderVariableIsReadByTheUsesThatMayReadIt(string $code, string $expected): void
	{
		$this->judge("\$x = 1;\n\$n = (string) \$_GET['n'];\ninclude __DIR__ . '/part.php';", 'int', $code, $expected);
	}

	/**
	 * @return iterable<string, array{string, string}> the code of the included file; what reads its header's $x, Read
	 *     where it is known to be read
	 */
	public static function provideUses(): iterable
	{
		// What only writes reads nothing.
		yield 'an assignment by name' => ['$$n = 1;', self::Unused];
		yield 'a destructuring by name' => ['[$$n] = [1];', self::Unused];
		yield 'a nested destructuring by name' => ['[[$y, $$n]] = [[1, 2]];', self::Unused];
		yield 'a foreach target by name' => ['foreach ([1] as $$n) {}', self::Unused];
		yield 'a reference bound by name' => ['$y = 1; $$n = &$y;', self::Unused];
		yield 'an unset by name' => ['unset($$n);', self::Unused];
		yield 'global by name at the top level' => ['global $$n;', self::Unused];
		yield 'extract()' => ['extract($_GET);', self::Unused];
		yield 'extract() overwriting' => ['extract($_GET, EXTR_OVERWRITE);', self::Unused];
		yield 'extract() with a prefix' => ["extract(\$_GET, EXTR_PREFIX_ALL, 'p');", self::Unused];
		yield 'extract() with a prefix of invalid names' => ["extract(\$_GET, EXTR_PREFIX_INVALID, 'p');", self::Unused];
		yield 'extract() of references' => ['extract($_GET, EXTR_REFS);', self::Unused];
		yield 'extract() by call_user_func()' => ["call_user_func('extract', \$_GET);", self::Unused];
		yield 'an assignment of a key of $GLOBALS' => ['$GLOBALS[$n] = 1;', self::Unused];
		yield 'a destructuring into a key of $GLOBALS' => ['[$GLOBALS[$n]] = [1];', self::Unused];
		yield 'an unset of a key of $GLOBALS' => ['unset($GLOBALS[$n]);', self::Unused];
		yield 'a global by name nothing reads' => ['function f(string $n): void { global $$n; $$n = 1; }', self::Unused];
		yield 'a global by name beside other reads' => ['function f(string $n): void { global $$n; echo $n; }', self::Unused];

		// What sees no variable of the file.
		yield 'get_defined_vars() in an arrow function' => ['$f = static fn (): array => get_defined_vars();', self::Unused];
		yield 'a variable variable in an arrow function' => ['$f = static fn (string $n) => $$n;', self::Unused];

		// What depends on whether the variable exists.
		yield 'extract() skipping what exists' => ['extract($_GET, EXTR_SKIP);', 'extract()'];
		yield 'extract() skipping references' => ['extract($_GET, EXTR_SKIP | EXTR_REFS);', 'extract()'];
		yield 'extract() of what exists' => ['extract($_GET, EXTR_IF_EXISTS);', 'extract()'];
		yield 'extract() prefixing what exists' => ["extract(\$_GET, EXTR_PREFIX_SAME, 'p');", 'extract()'];
		yield 'extract() prefixing if it exists' => ["extract(\$_GET, EXTR_PREFIX_IF_EXISTS, 'p');", 'extract()'];
		yield 'extract() of flags not known' => ['extract($_GET, (int) $n);', 'extract()'];
		yield 'extract() of unpacked arguments' => ['extract(...$_GET);', 'extract()'];
		yield 'extract() of known names skipping it' => ["extract(['x' => 2], EXTR_SKIP);", self::Read];
		yield 'extract() of other known names skipping them' => ["extract(['y' => 2], EXTR_SKIP);", self::Unused];

		// What reads any.
		yield 'a variable variable' => ['echo $$n;', 'a variable variable'];
		yield 'a guarded variable variable' => ['echo isset($$n) ? 1 : 2;', 'a variable variable'];
		yield 'an operator on a variable variable' => ["\$\$n .= 'a';", 'a variable variable'];
		yield 'an increment of a variable variable' => ['$$n++;', 'a variable variable'];
		yield 'an offset of a variable variable written' => ['$$n[] = 1;', 'a variable variable'];
		yield 'a reference to a variable variable' => ['$y = &$$n;', 'a variable variable'];
		yield 'a default of a variable variable' => ['$$n ??= 1;', 'a variable variable'];
		yield 'a default of a key of $GLOBALS' => ['$GLOBALS[$n] ??= 1;', '$GLOBALS'];
		yield 'an iterated variable variable' => ['foreach ($$n as $y) {}', 'a variable variable'];
		yield 'a property of a variable variable written' => ['$$n->p = 1;', 'a variable variable'];
		yield 'a called variable variable' => ['$$n();', 'a variable variable'];
		yield 'an interpolated variable variable' => ['echo "a{$$n}";', 'a variable variable'];
		yield 'a key of $GLOBALS in an arrow function' => ['$f = static fn (string $n) => $GLOBALS[$n];', '$GLOBALS'];
		yield 'an argument by name' => ['var_dump($$n);', 'a variable variable'];
		yield 'compact()' => ['var_dump(compact($n));', 'compact()'];
		yield 'compact() by call_user_func()' => ["call_user_func('compact', \$n);", 'call_user_func()'];
		yield 'get_defined_vars()' => ['var_dump(get_defined_vars());', 'get_defined_vars()'];
		yield 'eval' => ['eval($n);', 'eval'];
		yield 'eval in a function' => ['function f(string $c): void { eval($c); }', 'eval'];
		yield 'eval in an arrow function' => ['$f = static fn (string $c) => eval($c);', 'eval'];
		yield 'a key of $GLOBALS' => ['echo $GLOBALS[$n];', '$GLOBALS'];
		yield '$GLOBALS' => ['var_dump($GLOBALS);', '$GLOBALS'];
		yield 'an offset of a key of $GLOBALS written' => ["\$GLOBALS[\$n]['a'] = 1;", '$GLOBALS'];
		yield 'a global by name of a body reading the name' => [
			'function f(string $n): void { global $$n; echo $x; }',
			'a variable variable',
		];

		yield 'a global by name of a body reading by name' => [
			'function f(string $n): void { global $$n; var_dump(get_defined_vars()); }',
			'a variable variable',
		];

		// Known names are read exactly.
		yield 'the known name' => ["\$k = 'x'; echo \$\$k;", self::Read];
		yield 'another known name' => ["\$y = 1; \$k = 'y'; echo \$\$k;", self::Unused];
		yield 'a few known names' => ["foreach (['y', 'x'] as \$k) { echo \$\$k; }", self::Read];
		yield 'a few other known names' => ["foreach (['y', 'z'] as \$k) { echo \$\$k; }", self::Unused];
		yield 'an operator on the known name' => ["\$k = 'x'; \$\$k .= 'a';", self::Read];
		yield 'compact() of the known name' => ["\$k = 'x'; var_dump(compact(\$k));", self::Read];
		yield 'compact() of another known name' => ["\$k = 'y'; var_dump(compact(\$k));", self::Unused];
		yield 'compact() of known names' => ["\$k = ['y', ['x']]; var_dump(compact('z', \$k));", self::Read];
		yield 'compact() of other known names' => ["\$k = ['y', ['z']]; var_dump(compact('z', \$k));", self::Unused];
		yield 'compact() of unpacked known names' => ["\$k = ['y', 'x']; var_dump(compact(...\$k));", self::Read];
		yield 'compact() of a known and an unknown name' => ["\$k = 'y'; var_dump(compact(\$k, \$n));", 'compact()'];
		yield 'compact() by call_user_func() of the known name' => ["\$k = 'x'; call_user_func('compact', \$k);", self::Read];
		yield 'the known key of $GLOBALS' => ["\$k = 'x'; echo \$GLOBALS[\$k];", self::Read];
		yield 'another known key of $GLOBALS' => ["\$k = 'y'; echo \$GLOBALS[\$k];", self::Unused];
		yield 'a known key of $GLOBALS in a function' => ["function f(): void { \$k = 'x'; echo \$GLOBALS[\$k]; }", self::Read];
		yield 'another known key of $GLOBALS in a function' => ["function f(): void { \$k = 'y'; echo \$GLOBALS[\$k]; }", self::Unused];
		yield 'the known global' => ["function f(): void { \$k = 'x'; global \$\$k; echo \$x; }", self::Read];
		yield 'another known global' => ["function f(): void { \$k = 'y'; global \$\$k; echo \$x; }", self::Unused];

		// A name is known only where nothing unknown may have changed it.
		yield 'a name extract() may change' => ["\$k = 'y'; extract(\$_GET); echo \$\$k;", 'a variable variable'];
		yield 'a name assigned after extract()' => ["extract(\$_GET); \$k = 'y'; echo \$\$k;", self::Unused];
		yield 'a name extract() may change in a function' => [
			"function f(array \$row): void { \$k = 'y'; extract(\$row); echo \$GLOBALS[\$k]; }",
			'$GLOBALS',
		];

		yield 'a name a write of known names replaces' => [
			"\$k = 'y'; extract(['k' => 'x']); echo \$\$k;",
			self::Read,
		];

		yield 'a name a reference changes' => ["\$k = 'y'; \$r = &\$k; \$r = 'x'; echo \$\$k;", self::Read];
		yield 'a name a write in a block may change' => [
			"\$k = 'y'; if (\$n) extract(\$_GET); echo \$\$k;",
			'a variable variable',
		];

		yield 'a name in a trait' => [
			"trait T { function m(): void { \$k = 'y'; echo \$GLOBALS[\$k]; } } class C { use T; }",
			'$GLOBALS',
		];

		yield 'extract() of known flags in a variable' => ['$flags = EXTR_PREFIX_ALL; extract($_GET, $flags);', self::Unused];
		yield 'compact() of nested names not known' => ["\$k = ['y', [\$n]]; var_dump(compact(\$k));", 'compact()'];

		yield 'extract() of flags another one may change' => [
			'$flags = EXTR_OVERWRITE; extract($_GET); extract($_GET, $flags);',
			'extract()',
		];

		yield 'a global by name of a body including a file' => [
			"function f(string \$n): void { global \$\$n; include __DIR__ . '/missing.php'; }",
			'a variable variable',
		];

		yield 'a global by name an arrow function reads' => [
			'function f(string $n): Closure { global $$n; return static fn () => $x; }',
			'a variable variable',
		];

		// The value passed is gone.
		yield 'a read by name after an assignment' => ['$x = 1; echo $$n;', self::Unused];
		yield 'compact() after an assignment' => ['$x = 1; var_dump(compact($n));', self::Unused];
		yield 'eval after an assignment' => ['$x = 1; eval($n);', self::Unused];
		yield 'the known name after an assignment' => ["\$x = 1; \$k = 'x'; echo \$\$k;", self::Unused];
		yield 'a read by name after an assignment on some path' => ['if ($n) { $x = 1; } echo $$n;', 'a variable variable'];

		yield 'code that is not analysed' => ["\$k = 'y'; if (false) { echo \$\$k; }", self::Unused];
	}

	/**
	 * @dataProvider provideParsed
	 */
	public function testParseStrOfOneArgumentReadsAnArrayItMayAppendTo(
		string $type,
		string $code,
		string $below80
	): void
	{
		$this->judge(
			"\$x = null;\n\$q = \$_GET['q'];\ninclude __DIR__ . '/part.php';",
			$type,
			$code,
			PHP_VERSION_ID < 80_000 ? $below80 : self::Unused,
		);
	}

	/**
	 * @return iterable<string, array{string, string, string}>
	 */
	public static function provideParsed(): iterable
	{
		yield 'no array' => ['int', 'parse_str((string) $_GET["q"]);', self::Unused];
		yield 'an array' => ['array<string>', 'parse_str((string) $_GET["q"]);', 'parse_str()'];
		yield 'a known string' => ['array<string>', 'parse_str("x=1");', self::Unused];
		yield 'a known string appending' => ['array<string>', 'parse_str("x[]=1");', self::Read];
		yield 'a known string appending to another' => ['array<string>', 'parse_str("y[]=1");', self::Unused];
	}

	/**
	 * @dataProvider provideLocal
	 */
	public function testAFileRunInAFunctionIsJudgedByWhatSeesTheFunctionsVariables(string $code, string $expected): void
	{
		$this->judge(
			"function run(string \$n): void { \$x = 1; include __DIR__ . '/part.php'; }",
			'int',
			$code,
			$expected,
		);
	}

	/**
	 * @return iterable<string, array{string, string}>
	 */
	public static function provideLocal(): iterable
	{
		yield 'a read by name' => ['echo $$n;', 'a variable variable'];
		yield 'a write by name' => ['$$n = 1;', self::Unused];
		yield 'the known name' => ["\$k = 'x'; echo \$\$k;", self::Read];
		yield 'the scope' => ['var_dump(get_defined_vars());', 'get_defined_vars()'];
		yield 'eval' => ['eval($n);', 'eval'];
		yield 'an operator on another known name' => ["\$k = 'y'; \$\$k .= 'a';", self::Unused];
		yield 'a function reading its own scope by name' => [
			'function f(): void { var_dump(get_defined_vars()); }',
			self::Unused,
		];

		yield 'a function evaluating code' => ['function f(string $c): void { eval($c); }', self::Unused];
		yield '$GLOBALS' => ['var_dump($GLOBALS);', self::Unused];
		yield 'a global by name in a function it declares' => [
			'function f(string $n): void { global $$n; echo $x; }',
			self::Unused,
		];
	}

	public function testAFileRunInAFunctionAndAtTheTopLevelIsJudgedByBoth(): void
	{
		$page = "\$x = 1;\ninclude __DIR__ . '/part.php';\n"
			. "function run(string \$n): void { \$x = 1; include __DIR__ . '/part.php'; }";
		$this->judge($page, 'int', 'var_dump(get_defined_vars());', 'get_defined_vars()');
	}

	public function testAGlobalOfAFileRunInAFunctionAndAtTheTopLevelIsJudged(): void
	{
		$page = "\$x = 1;\ninclude __DIR__ . '/part.php';\n"
			. "function run(string \$n): void { \$x = 1; include __DIR__ . '/part.php'; }";
		$this->judge($page, 'int', 'var_dump($GLOBALS);', '$GLOBALS');
	}

	private function judge(string $page, string $type, string $code, string $expected): void
	{
		$part = $this->directory . '/part.php';
		file_put_contents($this->directory . '/page.php', "<?php\n" . $page . "\n");
		file_put_contents($part, "<?php\n/** @var " . $type . " \$x */\necho 'part';\n" . $code . "\n");
		self::getContainer()->getByType(SummaryStore::class)->build([$this->directory . '/page.php', $part]);
		$found = array_map(static fn ($error): string => $error->getMessage(), $this->gatherAnalyserErrors([$part]));
		if ($expected === self::Read) {
			self::assertSame([], $found);

			return;
		}

		self::assertSame(
			[$expected === self::Unused
				? 'Variable $x declared by the file header is never read by the file or the files it includes.'
				: sprintf(
					'Variable $x declared by the file header is not read by the known code, but %s in %s on line 4 may use it by name.',
					$expected,
					$part,
				)],
			$found,
		);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return Extension::configs();
	}

}
