<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Integration;

use function file_get_contents;
use function file_put_contents;
use function sprintf;
use const FILE_APPEND;

/**
 * A header variable the file does not read, but a function it calls may, as a global.
 */
final class CalledReadsTest extends AnalysedDirectoryCase
{

	private const Input = "/** @var int \$x */\n";

	private const Page = "\$x = 1;\n";

	private const Unused = 'a.php:2:Variable $x declared by the file header is never read by the file or the files it includes.';

	private const NotJudged = 'a.php:2:Variable $x declared by the file header is not read by the known code, but ';

	public function testAFunctionDeclaredInAnotherFile(): void
	{
		$this->assertCalls(false);
	}

	public function testWhatACallDoesNotShowMayReadWithTheOption(): void
	{
		$this->turnOn();
		$this->assertCalls(true);
	}

	public function testATagOnlyAnUnseenReadMayNeedIsRemovedUnlessTheOptionIsOn(): void
	{
		$code = self::Input . "\$_GET['a']();\n";
		$this->write('src/page.php', self::Page . self::include('a'));
		$this->write('src/a.php', $code);
		$file = $this->directory . '/src/a.php';
		$configuration = $this->directory . '/phpstan.neon';
		$default = file_get_contents($configuration);
		$this->turnOn();
		$this->findings(['--fix']);
		self::assertSame("<?php\n" . $code, file_get_contents($file));

		file_put_contents($configuration, $default);
		$this->findings(['--fix']);
		self::assertSame("<?php\n\$_GET['a']();\n", file_get_contents($file));
	}

	public function testAFileRunOnlyInAFunctionReadsNoGlobalByItsHeader(): void
	{
		$own = "echo 1;\nfunction %s(): void\n{\n\tglobal \$x;\n\techo \$x;\n}\n";
		$inFunction = static fn (string $directory): string => 'function ' . $directory . "InFunction(): void\n{\n\t"
			. self::Page . "\t" . self::include('a') . "}\n";
		$this->assertCases([
			'binds' => [
				['page' => $inFunction('binds'), 'a' => self::Input . sprintf($own, 'bindsOwn')],
				[self::Unused],
			],
			'key' => [['page' => $inFunction('key'), 'a' => self::Input . "echo \$GLOBALS['x'];\n"], [self::Unused]],
			'keyAndOwn' => [['page' => $inFunction('keyAndOwn'), 'a' => self::Input . "echo \$GLOBALS['x'] . \$x;\n"], []],
			'included' => [
				[
					'page' => $inFunction('included'),
					'a' => self::Input . self::include('b'),
					'b' => sprintf($own, 'includedOwn'),
				],
				[self::Unused],
			],
			'alsoAtTheTopLevel' => [
				[
					'page' => $inFunction('alsoAtTheTopLevel'),
					'other' => self::Page . self::include('a'),
					'a' => self::Input . sprintf($own, 'alsoOwn'),
				],
				[],
			],
		]);
	}

	public function testAssertOfAStringRunsItBelowPhp8(): void
	{
		file_put_contents($this->directory . '/phpstan.neon', "\tphpVersion: 70400\n", FILE_APPEND);
		$file = static fn (string $code): array => ['page' => self::Page . self::include(
			'a',
		), 'a' => self::Input . $code];
		$opaque = static fn (string $directory): string => self::NotJudged . 'assert() in src/' . $directory
			. '/a.php may use it by name.';
		$this->assertCases([
			'variable' => [$file("\$code = '\$x > 0';\nassert(\$code);\n"), [$opaque('variable')]],
			'unknown' => [$file("assert(\$_GET['a']);\n"), [$opaque('unknown')]],
			'called' => [$file("assert(trim(' \$x '));\n"), [$opaque('called')]],
			'inAFunction' => [
				$file("echo 1;\nfunction assertsCode(string \$code): void\n{\n\tassert(\$code);\n}\n"),
				[$opaque('inAFunction')],
			],
			'writtenByName' => [
				$file("\$flag = true;\nextract(\$_GET);\nassert(\$flag);\n"),
				[$opaque('writtenByName')],
			],
			'boolean' => [
				$file("\$flag = rand(0, 1) === 1;\nassert(\$flag);\nassert(is_int(rand()));\nassert(!\$flag || isset(\$other));\n"),
				[self::Unused],
			],
			'runInAFunction' => [
				[
					'page' => "function assertsIncluding(): void\n{\n\t" . self::Page . "\t" . self::include(
						'a',
					) . "}\n",
					'a' => self::Input . "\$f = static function (string \$code): void {\n\tassert(\$code);\n};\n",
				],
				[self::Unused],
			],
		]);
	}

	public function testAssertOfAStringIsAValueSincePhp8(): void
	{
		file_put_contents($this->directory . '/phpstan.neon', "\tphpVersion: 80000\n", FILE_APPEND);
		$this->assertCases([
			'value' => [
				['page' => self::Page . self::include('a'), 'a' => self::Input . "assert(\$_GET['a']);\n"],
				[self::Unused],
			],
		]);
	}

	private function turnOn(): void
	{
		file_put_contents(
			$this->directory . '/phpstan.neon',
			"\torisai:\n\t\tspaghetti:\n\t\t\tunseenCallsMayRead: true\n",
			FILE_APPEND,
		);
	}

	/**
	 * @param bool $unseen whether what a call does not show may read the variable
	 */
	private function assertCalls(bool $unseen): void
	{
		$this->write(
			'src/functions.php',
			"function readBound(): void\n{\n\tglobal \$x;\n\techo \$x;\n}\n\n"
			. "function readKey(): void\n{\n\techo \$GLOBALS['x'];\n}\n\n"
			. "function readWritten(): void\n{\n\t\$GLOBALS['x'] = 2;\n}\n\n"
			. "function readOther(): void\n{\n\tglobal \$y;\n\techo \$y;\n}\n\n"
			. "function readNamed(string \$name): void\n{\n\tglobal \$\$name;\n\techo \$\$name;\n}\n\n"
			. "function readNamedKnown(string \$name): void\n{\n\tglobal \$\$name;\n\techo \$y ?? 1;\n}\n\n"
			. "function readCalling(callable \$callback): void\n{\n\t\$callback();\n}\n\n"
			. "function readCallingAll(int \$i, callable ...\$callbacks): void\n{\n}\n\n"
			. "function readDeepOther(): void\n{\n\treadDeeperOther();\n}\n\n"
			. "function readDeeperOther(): void\n{\n\treadDeepestOther();\n}\n\n"
			. "function readDeepestOther(): void\n{\n\treadOther();\n\t(function (): void {\n\t\treadBound();\n\t})();\n}\n\n"
			. "function readDeep(): void\n{\n\treadDeeper();\n}\n\n"
			. "function readDeeper(): void\n{\n\treadDeepest();\n\treadDeeper();\n}\n\n"
			. "function readDeepest(): void\n{\n\treadBound();\n}\n\n"
			. "function readTooDeep(): void\n{\n\treadDeep();\n}\n\n"
			. "function readGiven(\\Reader &\$reader): void\n{\n\t\$reader->readAny();\n}\n\n"
			. "function readRecursive(int \$i): int\n{\n\treturn \$i > 0 ? readRecursive(\$i - 1) : 0;\n}\n\n"
			. "interface Reading\n{\n\n\tpublic function readAny(): void;\n\n}\n\n"
			. "final class ReadText\n{\n\n\tpublic function __toString(): string\n\t{\n\t\treadBound();\n\n\t\treturn '';\n\t}\n\n}\n\n"
			. "/** @param \\ReadText|null \$text */\nfunction printText(\$text): void\n{\n\techo \$text;\n}\n\n"
			. "final class ReadHolder\n{\n\n\tprivate \\ReaderOfX \$reader;\n\n\tprivate \\ReadText \$text;\n\n"
			. "\tpublic function __construct()\n\t{\n\t\t\$this->reader = new ReaderOfX();\n\t\t\$this->text = new ReadText();\n\t}\n\n"
			. "\tpublic static function reading(): \\Reading\n\t{\n\t\treturn new ReaderOfX();\n\t}\n\n"
			. "\tpublic function readHeld(): void\n\t{\n\t\t\$this->reader->readAny();\n\t}\n\n"
			. "\tpublic function readTime(\\DateTime \$time): void\n\t{\n\t\techo \$time->format('Y');\n\t}\n\n"
			. "\tpublic function printHeld(): void\n\t{\n\t\techo \"{\$this->text}\";\n\t}\n\n}\n\n"
			. "class ReadBase\n{\n\n\tfinal public function __construct()\n\t{\n\t}\n\n"
			. "\tpublic static function create(): self\n\t{\n\t\treturn new static();\n\t}\n\n"
			. "\tpublic static function given(): self\n\t{\n\t\treturn new ReadOverriding();\n\t}\n\n"
			. "\tpublic function readBase(): void\n\t{\n\t}\n\n}\n\n"
			. "final class ReadOverriding extends ReadBase\n{\n\n\tpublic function readBase(): void\n\t{\n\t\treadBound();\n\t}\n\n"
			. "\tpublic function readParent(): void\n\t{\n\t\tparent::readBase();\n\t}\n\n}\n\n"
			. "abstract class ReadStatic\n{\n\n\tabstract public static function any(): void;\n\n}\n\n"
			. "final class ReadMagic\n{\n\n\t/**\n\t * @param array<mixed> \$arguments\n\t */\n"
			. "\tpublic function __call(string \$name, array \$arguments): void\n\t{\n\t\treadBound();\n\t}\n\n"
			. "\t/**\n\t * @param array<mixed> \$arguments\n\t */\n"
			. "\tpublic static function __callStatic(string \$name, array \$arguments): void\n\t{\n\t\treadBound();\n\t}\n\n}\n\n"
			. "abstract class Reader\n{\n\n\tpublic static function make(): self\n\t{\n\t\treturn new ReaderOfX();\n\t}\n\n"
			. "\tpublic static function all(): void\n\t{\n\t\treadBound();\n\t}\n\n"
			. "\tpublic static function given(): void\n\t{\n\t\tarray_map([self::class, 'all'], [1]);\n\t}\n\n"
			. "\tpublic function read(): void\n\t{\n\t\t\$this->readX();\n\t}\n\n"
			. "\tprivate function readX(): void\n\t{\n\t\treadBound();\n\t}\n\n"
			. "\tabstract public function readAny(): void;\n\n}\n\n"
			. "final class ReaderOfX extends Reader implements Reading\n{\n\n\tpublic function readAny(): void\n\t{\n\t\treadBound();\n\t}\n\n}\n",
		);
		$this->write('lib/declares.php', "/** @orisai-spaghetti-var-out int \$y */\n\$y = 1;\n");
		$file = static fn (string $code): array => ['page' => self::Page . self::include(
			'a',
		), 'a' => self::Input . $code];
		$notJudged = static fn (string $why): string => $unseen ? self::NotJudged . $why : self::Unused;
		$byName = $notJudged('a variable variable in src/functions.php may use it by name.');
		$call = static fn (string $directory, string $in = 'a'): string => $notJudged('a call in src/' . $directory . '/'
			. $in . '.php cannot be resolved to a function, which may read it through global.');
		$inBody = $notJudged('a function in src/functions.php makes a call that cannot be resolved to a function, which '
			. 'may read it through global.');
		$tooDeep = $notJudged('a function in src/functions.php calls functions too deep to follow, which may read it '
			. 'through global.');
		$string = static fn (string $in): string => $notJudged(
			'an object in src/' . $in . '.php is converted to a string by a method, which may read it through global.',
		);
		$this->assertCases([
			'global' => [$file("readBound();\n"), []],
			'key' => [$file("readKey();\n"), []],
			'written' => [$file("readWritten();\n"), []],
			'other' => [$file("readOther();\nstrlen('text');\n"), [self::Unused]],
			'optional' => [
				['a' => "/** @orisai-spaghetti-var-optional int \$x */\nreadBound();\n"] + $file(''),
				[],
			],
			'optionalUnused' => [
				['a' => "/** @orisai-spaghetti-var-optional int \$x */\nreadOther();\n"] + $file(''),
				[self::Unused],
			],
			'byName' => [$file("readNamed('x');\n"), [$byName]],
			'byNameKnown' => [$file("readNamedKnown('x');\n"), [self::Unused]],
			'including' => [
				$file("readIncluding();\n")
				+ ['functions' => "function readIncluding(): void\n{\n\t" . self::include(
					'c',
				) . "}\n", 'c' => "echo 1;\n"],
				[
					$notJudged(
						'a function in src/including/functions.php includes a file, which may read it through global.',
					),
				],
			],
			'deep' => [$file("readDeep();\n"), []],
			'tooDeep' => [$file("readTooDeep();\n"), [$tooDeep]],
			'staticMethod' => [$file("\\Reader::all();\n"), []],
			'typed' => [$file("\\Reader::make()->read();\n"), []],
			'assigned' => [$file("\$reader = new \\ReaderOfX();\n\$same = \$reader;\n\$same->readAny();\n"), []],
			'closureObject' => [
				$file("(static function (\\Reader \$given): \\Reader {\n\treturn \$given;\n})(\\Reader::make())->read();\n"),
				[],
			],
			'abstract' => [$file("\\Reader::make()->readAny();\n"), [$call('abstract')]],
			'declared' => [
				[
					'page' => self::Page . "\$reader = new \\ReaderOfX();\n" . self::include('a'),
					'a' => "/**\n * @var int \$x\n * @var \\Reader \$reader\n */\n\$reader->read();\n",
				],
				[],
			],
			'closure' => [$file("(function (): void {\n\treadBound();\n})();\n"), []],
			'callback' => [$file("array_map(static function (int \$i): void {\n\treadBound();\n}, [1]);\n"), []],
			'callbackName' => [$file("array_map('readBound', [1]);\n"), []],
			'callbackNamedArgument' => [
				$file("readCalling(callback: '\\readBound');\n"),
				[],
			],
			'callbackVariadic' => [$file("readCallingAll(1, 'strlen', 'readBound');\n"), []],
			'callbackNullable' => [$file("set_error_handler('readBound');\n"), []],
			'callbackStaticMethod' => [$file("call_user_func('Reader::all');\n"), []],
			'callbackOfAClass' => [$file("call_user_func(['\\Reader', 'all']);\ncall_user_func([\\Reader::class, 'all']);\n"), []],
			'callbackOfAnObject' => [$file("call_user_func([new \\ReaderOfX(), 'readAny']);\n"), []],
			'callbackInABody' => [$file("\\Reader::given();\n"), []],
			'callbackConstructor' => [$file("new \\CallbackFilterIterator(new \\ArrayIterator([1]), 'readBound');\n"), []],
			'callbackNoCallable' => [
				$file("strlen('readBound');\nreadMissing('readBound');\narray_map('readOther', ['readBound']);\n"),
				[self::Unused],
			],
			'callbackNoName' => [
				$file("call_user_func('');\ncall_user_func([]);\ncall_user_func(['', 'a']);\ncall_user_func(['Reader', '']);\n"
					. "call_user_func('::a');\ncall_user_func(['Reader', 'parent::a']);\ncall_user_func('missing');\n"),
				[self::Unused],
			],
			'callbackUnpacked' => [
				$file("array_map(...['readBound', [1]]);\n"),
				[$call('callbackUnpacked')],
			],
			'callbackArrow' => [$file("array_map(static fn (int \$i) => \\Reader::all(), [1]);\n"), []],
			'calledLiteral' => [$file("'readBound'();\n"), []],
			'calledLiteralMethod' => [$file("['Reader', 'all']();\n"), []],
			'variableFunction' => [$file("\$name = 'readBound';\n\$name();\n"), []],
			'variableFunctionOther' => [$file("\$name = 'readOther';\n\$name();\n"), [self::Unused]],
			'variableUnknown' => [
				$file("\$call = [\$_GET['a'], 'read'];\n\$call();\n"),
				[$call('variableUnknown')],
			],
			'ownFunction' => [$file("echo 1;\nfunction readByOwn(): void\n{\n\treadBound();\n}\n"), []],
			'ownClosure' => [$file("\$own = static fn (): int => 1;\necho \$own();\n"), [self::Unused]],
			'unknownClosure' => [
				$file("\$own = static fn (): int => 1;\nif (rand(0, 1) === 1) {\n\t\$own = \$_GET['a'];\n}\n\necho \$own();\n"),
				[$call('unknownClosure')],
			],
			'ownByName' => [
				$file("echo 1;\nfunction readOwn(): void\n{\n\techo \$GLOBALS[\$_GET['a']];\n}\n"),
				[self::NotJudged . '$GLOBALS in src/ownByName/a.php may use it by name.'],
			],
			'deepUnknown' => [$file("readCalling('any');\n"), [$inBody]],
			'lastBody' => [$file("readDeepOther();\n"), [$tooDeep]],
			'recursive' => [$file("readRecursive(5);\n"), [self::Unused]],
			'interface' => [$file("\\ReadHolder::reading()->readAny();\n"), [$call('interface')]],
			'held' => [$file("(new \\ReadHolder())->readHeld();\n"), [$inBody]],
			'heldOfPhp' => [$file("(new \\ReadHolder())->readTime(new \\DateTime());\n"), [self::Unused]],
			'heldPrinted' => [$file("(new \\ReadHolder())->printHeld();\n"), [$string('functions')]],
			'printedParameter' => [$file("printText(new \\ReadText());\n"), [$string('functions')]],
			'printedInAClosure' => [
				$file("(static function (\\ReadText \$text): void {\n\techo \$text;\n})(new \\ReadText());\n"),
				[$string('printedInAClosure/a')],
			],
			'echoed' => [$file("echo new \\ReadText();\n"), [$string('echoed/a')]],
			'printed' => [$file("print \$text = new \\ReadText();\n"), [$string('printed/a')]],
			'concatenated' => [$file("\$text = new \\ReadText();\necho 'a' . \$text;\n"), [$string('concatenated/a')]],
			'appended' => [$file("\$text = 'a';\n\$text .= new \\ReadText();\n"), [$string('appended/a')]],
			'interpolated' => [$file("\$text = new \\ReadText();\necho \"a {\$text}\";\n"), [$string('interpolated/a')]],
			'cast' => [$file("\$text = (string) new \\ReadText();\n"), [$string('cast/a')]],
			'stringArgument' => [$file("echo trim(new \\ReadText());\n"), [$string('stringArgument/a')]],
			'stringArgumentVariadic' => [
				$file("printf('%s %s', 'a', new \\ReadText());\n"),
				[$string('stringArgumentVariadic/a')],
			],
			'objectArgument' => [$file("get_class(new \\ReadText());\nprintText(null);\n"), [$string('functions')]],
			'noString' => [
				$file("\$text = new \\ReadText();\n\$same = \$text;\n"
					. "echo get_class(\$same), (int) method_exists(\$same, 'a'), new \\LogicException('a');\n"),
				[self::Unused],
			],
			'printedInOwnFunction' => [
				$file("echo 1;\nfunction printOwn(\\ReadText \$text): void\n{\n\techo \$text;\n}\n"),
				[$string('printedInOwnFunction/a')],
			],
			'overridden' => [
				$file("\\ReadBase::given()->readBase();\n"),
				[$call('overridden')],
			],
			'overriddenElsewhere' => [$file("(new \\ReadBase())->readBase();\n"), [self::Unused]],
			'magicMethod' => [$file("(new \\ReadMagic())->any();\n"), [$call('magicMethod')]],
			'magicStatic' => [$file("\\ReadMagic::any();\n"), [$call('magicStatic')]],
			'missingMethod' => [$file("(new \\ReadText())->any();\n\\ReadText::any();\n"), [self::Unused]],
			'missingClass' => [$file("new \\ReadNone();\n\\ReadNone::any();\n"), [self::Unused]],
			'noConstructor' => [$file("new \\ReadText();\n"), [self::Unused]],
			'anonymousClass' => [
				$file("new class {\n\n\tpublic function __construct()\n\t{\n\t\treadBound();\n\t}\n\n};\n"),
				[$call('anonymousClass')],
			],
			'anonymousExtending' => [$file("new class extends \\ReadBase {\n\n};\n"), [$call('anonymousExtending')]],
			'anonymousPlain' => [$file("new class {\n\n};\n"), [self::Unused]],
			'newStatic' => [$file("\\ReadBase::create();\n"), [$inBody]],
			'callbackVariable' => [
				$file("\$callback = static function (int \$i): void {\n\treadBound();\n};\narray_map(\$callback, [1]);\n"),
				[],
			],
			'callbackUnknown' => [$file("array_map(\$_GET['a'], [1]);\n"), [$call('callbackUnknown')]],
			'callbackUnknownMethod' => [
				$file("array_map([\\Reader::class, \$_GET['a']], [1]);\n"),
				[$call('callbackUnknownMethod')],
			],
			'callbackUnknownObject' => [
				$file("array_map([\$_GET['a'], 'read'], [1]);\n"),
				[$call('callbackUnknownObject')],
			],
			'variableMagic' => [
				$file("\$name = 'ReadMagic::any';\n\$name();\n"),
				[$call('variableMagic')],
			],
			'abstractStatic' => [
				$file("\\ReadStatic::any();\n"),
				[$call('abstractStatic')],
			],
			'noClass' => [
				$file("(static function (): void {\n\tself::any();\n})();\n"),
				[
					$notJudged('a function in src/noClass/a.php makes a call that cannot be resolved to a function, which may '
						. 'read it through global.'),
				],
			],
			'parent' => [$file("(new \\ReadOverriding())->readParent();\n"), [self::Unused]],
			'firstClassCallable' => [
				$file("array_map(readNamedKnown(...), ['a']);\narray_map(static fn (int \$i): int => \$i, [1]);\n"),
				[self::Unused],
			],
			'unpacked' => [$file("echo max(...[1, 2]);\n"), [self::Unused]],
			'callbackNull' => [$file("array_filter([1], null);\nset_error_handler(null);\n"), [self::Unused]],
			'callbackInAnArray' => [
				$file("preg_replace_callback_array(['/a/' => 'readBound'], 'a');\n"),
				[$call('callbackInAnArray')],
			],
			'missingFunction' => [$file("readMissing();\n"), [self::Unused]],
			'unknownFunction' => [$file("\$_GET['a']();\n"), [$call('unknownFunction')]],
			'unknownName' => [$file("\$name = 'a';\n\$\$name();\n"), [$call('unknownName')]],
			'unknownClass' => [$file("new \$_GET['a']();\n"), [$call('unknownClass')]],
			'unknownMethod' => [
				$file("(new \\ReaderOfX())->{\$_GET['a']}();\n"),
				[$call('unknownMethod')],
			],
			'unknownStatic' => [$file("\\Reader::{\$_GET['a']}();\n"), [$call('unknownStatic')]],
			'unknownObject' => [
				$file("foreach (\$_GET['a'] as \$item) {\n\t\$item->read();\n}\n"),
				[$call('unknownObject')],
			],
			'boundObject' => [
				$file("\$item = \$_GET['a'];\n\$other = &\$item;\n\$item->read();\n"),
				[$call('boundObject')],
			],
			'described' => [
				$file("/** @var \\Reader \$reader */\n\$reader = \$_GET['a'];\n\$reader->read();\n"),
				[],
			],
			'describedUnknown' => [
				$file("/** @var \$reader */\n\$reader = \$_GET['a'];\n\$reader->read();\n"),
				[$call('describedUnknown')],
			],
			'iterated' => [
				$file("foreach ([\\Reader::make()] as \$reader) {\n\t\$reader->read();\n}\n"),
				[],
			],
			'iteratedKey' => [
				$file("foreach (\$_GET['a'] as \$key => \$item) {\n\t\$key->read();\n}\n"),
				[$call('iteratedKey')],
			],
			'caught' => [
				$file("try {\n\treadOther();\n} catch (\\LogicException | \\RuntimeException \$e) {\n\techo \$e->getMessage();\n}\n"),
				[self::Unused],
			],
			'passed' => [
				$file("\$reader = \\Reader::make();\nreadGiven(\$reader);\n\$reader->read();\n"),
				[],
			],
			'conditional' => [
				[
					'page' => self::Page . "\$reader = null;\n" . self::include('a'),
					'a' => "/**\n * @var int \$x\n * @var \\Reader|null \$reader\n */\n"
						. "if (rand(0, 1) === 1) {\n\t\$reader = \\Reader::make();\n}\n\nif (\$reader !== null) {\n\t\$reader->read();\n}\n",
				],
				[],
			],
			'dynamicObject' => [$file("\$name = 'a';\n\$\$name->read();\n"), [$call('dynamicObject')]],
			'selfAssigned' => [
				$file("\$item = new \\ReaderOfX();\nwhile (rand(0, 1) === 1) {\n\t\$item = \$item->next();\n}\n\n\$item->read();\n"),
				[$call('selfAssigned')],
			],
			'included' => [['b' => "readBound();\n"] + $file(self::include('b')), []],
			'includedUnknown' => [
				['b' => "\$_GET['a']();\n"] + $file(self::include('b')),
				[$call('includedUnknown', 'b')],
			],
			'outside' => [
				$file(self::include('../../lib/declares')),
				[
					'a.php:3:Included file lib/declares.php is outside the analysed paths: what it does is not followed.',
					self::Unused,
				],
			],
			'inFunction' => [
				[
					'page' => "function readAround(): void\n{\n\t" . self::Page . "\t" . self::include('a') . "}\n",
				] + $file("readBound();\n\$_GET['a']();\n"),
				[self::Unused],
			],
			'page' => [['page' => self::include('a'), 'a' => "echo 1;\n", 'b' => self::Input . "readBound();\n"], []],
		]);
	}

	public function testAnEditOfWhatACallDoesNotShowIsSeen(): void
	{
		$this->turnOn();
		$this->write('src/page.php', self::Page . self::include('a'));
		$this->write('src/a.php', self::Input . "\\EditedCaller::make()->call();\n(new \\EditedCaller())->call();\n");
		$this->write(
			'src/caller.php',
			"class EditedCaller\n{\n\n\tpublic static function make(): self\n\t{\n\t\treturn new self();\n\t}\n\n"
				. "\tpublic function call(): void\n\t{\n\t\t\$this->called();\n\t}\n\n"
				. "\tprotected function called(): void\n\t{\n\t\techo EditedGiver::given();\n\t}\n\n}\n",
		);
		$giver = static fn (string $type): string => "class EditedGiver\n{\n\n\tpublic static function given(): " . $type
			. "\n\t{\n\t\treturn new " . $type . "();\n\t}\n\n}\n";
		$text = static fn (string $body): string => "class EditedText extends \\LogicException\n{\n\n" . $body . "}\n";
		$this->write('src/giver.php', $giver('\\EditedText'));
		$this->write('src/text.php', $text(''));
		self::assertSame([self::Unused], $this->findings([]));

		$this->write(
			'src/text.php',
			$text("\tpublic function __toString(): string\n\t{\n\t\treturn '';\n\t}\n\n"),
		);
		$converted = self::NotJudged
			. 'an object in src/caller.php is converted to a string by a method, which may read it through global.';
		self::assertSame([$converted], $this->findings([]));

		$this->write('src/giver.php', $giver('\\LogicException'));
		self::assertSame([self::Unused], $this->findings([]));

		$subclass = "class EditedSubclass extends EditedCaller\n{\n\n"
			. "\tprotected function called(): void\n\t{\n\t}\n\n}\n";
		$this->write('src/subclass.php', $subclass);
		self::assertSame(
			[
				self::NotJudged . 'a function in src/caller.php makes a call that cannot be resolved to a function, which may '
					. 'read it through global.',
			],
			$this->findings([]),
		);
	}

	public function testAnEditOfTheFunctionIsSeen(): void
	{
		$function = static fn (string $variable): string => "function edited(): void\n{\n\tglobal \$" . $variable
			. ";\n\techo \$" . $variable . ";\n}\n";
		$this->write('src/page.php', self::Page . self::include('a'));
		$this->write('src/a.php', self::Input . "editedCaller();\n");
		$this->write('src/caller.php', "function editedCaller(): void\n{\n\tedited();\n}\n");
		$this->write('src/functions.php', $function('x'));
		self::assertSame([], $this->findings([]));

		$this->write('src/functions.php', $function('y'));
		self::assertSame([self::Unused], $this->findings([]));

		$this->write('src/functions.php', $function('x'));
		self::assertSame([], $this->findings([]));
	}

}
