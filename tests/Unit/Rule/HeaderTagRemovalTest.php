<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Rule;

use OriPhpstan\Spaghetti\Rule\HeaderTagRemoval;
use OriPhpstan\Spaghetti\Summary\HeaderTags;
use PhpParser\Comment\Doc;
use PHPStan\Analyser\FixedErrorDiff;
use PHPStan\Fixable\Patcher;
use PHPStan\Testing\PHPStanTestCase;
use Tests\OriPhpstan\Spaghetti\Toolkit\ProjectPackages;
use function hash;
use function str_replace;
use function strlen;
use function strpos;
use function strrpos;
use function substr_count;

final class HeaderTagRemovalTest extends PHPStanTestCase
{

	protected function setUp(): void
	{
		parent::setUp();

		// PHPStan's own phpdoc-parser has to be loaded before an older one of the vendor directory.
		self::getContainer();
	}

	/**
	 * @return iterable<string, array{string, string|null}>
	 */
	public static function provideCode(): iterable
	{
		yield 'its line' => [
			"<?php\n/**\n * @var int \$x\n * @var int \$y\n */\n\n\n\$y;\n",
			"<?php\n/**\n * @var int \$y\n */\n\n\n\$y;\n",
		];

		yield 'a multi-line type and description' => [
			"<?php\n/**\n * @var array{\n *     a: int,\n * } \$x text\n *     more\n * @var int \$y\n */\n",
			"<?php\n/**\n * @var int \$y\n */\n",
		];

		yield 'not the paragraph after it' => [
			"<?php\n/**\n * @var int \$x text\n *\n * Other text.\n */\n",
			"<?php\n/**\n *\n * Other text.\n */\n",
		];

		yield 'without stars' => [
			"<?php\n/**\n\t@var int \$x\n\t@var int \$y\n*/\n",
			"<?php\n/**\n\t@var int \$y\n*/\n",
		];

		yield 'on the opening line' => [
			"<?php\n/** @var int \$x\n * @var int \$y */\n",
			"<?php\n/**\n * @var int \$y */\n",
		];

		yield 'on the closing line' => [
			"<?php\n/**\n * @var int \$y\n * @var int \$x */\n",
			"<?php\n/**\n * @var int \$y\n */\n",
		];

		yield 'on the closing line without stars' => [
			"<?php\n/**\n\t@var int \$y\n\t@var int \$x */\n",
			"<?php\n/**\n\t@var int \$y\n\t*/\n",
		];

		yield 'every tag of the variable but the output' => [
			"<?php\n/**\n * @var int \$x\n * @phan-var int \$x\n * @psalm-var int \$x\n * @phpstan-var int \$x\n"
			. " * @orisai-spaghetti-var-optional int \$x\n * @orisai-spaghetti-var-out int \$x\n */\n",
			"<?php\n/**\n * @orisai-spaghetti-var-out int \$x\n */\n",
		];

		yield 'what may be a tag in the description' => ["<?php\n/** @var int \$x @var int \$y */\n\$y;\n", null];
		yield 'a name another one starts with' => ["<?php\n/**\n * @var int \$xy\n */\n", null];
		yield 'the doc and the blank line after it' => ["<?php\n/** @var int \$x */\n\nuse A;\n", "<?php\nuse A;\n"];
		yield 'one of the blank lines around' => ["<?php\n\n/** @var int \$x */\n\n\nuse A;\n", "<?php\n\nuse A;\n"];
		yield 'the blank line after code' => [
			"<?php declare(strict_types = 1);\n/** @var int \$x */\n\n\$y;\n",
			"<?php declare(strict_types = 1);\n\n\$y;\n",
		];

		yield 'an indented doc' => ["<h1>\n<?php\n\t/**\n\t * @var int \$x\n\t */\n\techo 1;\n", "<h1>\n<?php\n\techo 1;\n"];
		yield 'code after the doc' => ["<?php\n\t/** @var int \$x */ echo 1;\n", "<?php\n\techo 1;\n"];
		yield 'the opening tag before the doc' => ["<?php /** @var int \$x */\n\necho 1;\n", "<?php\n\necho 1;\n"];
		yield 'tags around the doc' => ["<?php /** @var int \$x */ ?>\n<p>", "<?php ?>\n<p>"];
		yield 'nothing after the doc' => ["<?php\n\n/** @var int \$x */\n", "<?php\n"];
		yield 'nothing after the doc and the opening tag' => ['<?php /** @var int $x */', '<?php'];
	}

	/**
	 * @dataProvider provideCode
	 */
	public function testTheTagsOfAVariable(string $code, ?string $expected): void
	{
		self::assertSame($expected, self::removal($code)->without(['x']));
		self::assertSame(
			$expected !== null ? str_replace("\n", "\r\n", $expected) : null,
			self::removal(str_replace("\n", "\r\n", $code))->without(['x']),
		);
	}

	public function testADocThatHasToStayIsNotEmptied(): void
	{
		$code = "<?php\n/** @var int \$x */\n";

		self::assertNull(self::removal($code, false)->without(['x']));
		self::assertTrue(self::removal($code)->endsDoc(['x']));
		self::assertFalse(self::removal("<?php\n/** Text. @var */\n")->endsDoc(['x']));
	}

	public function testADocThatHasToStayTheHeaderKeepsATag(): void
	{
		$code = "<?php\n/**\n * Text.\n * @var int \$x\n * @var int \$y\n * @var int \$own\n */\n";

		self::assertNotNull(self::removal($code, false)->without(['x']));
		self::assertFalse(self::removal($code, false)->endsDoc(['x']));
		self::assertNull(self::removal($code, false)->without(['x', 'y']));
		self::assertTrue(self::removal($code, false)->endsDoc(['x', 'y']));
		self::assertNotNull(self::removal($code)->without(['x', 'y']));
		self::assertFalse(self::removal($code)->endsDoc(['x', 'y']));
	}

	/**
	 * @return iterable<string, array{string, list<string>, bool}>
	 */
	public static function provideDiffs(): iterable
	{
		$doc = "<?php\n/**\n * @var int \$x\n * @var int \$y\n */";

		yield 'the whole doc comment' => [$doc . "\n\necho 1;\n", ['x'], true];
		yield 'the whole doc comment at the end' => [$doc, ['y'], true];
		yield 'a last line without a newline' => ["<?php\n/**\n * Text.\n * @var int \$x */", ['x'], false];
		yield 'code on a last line without a newline' => ["<?php\n/** @var int \$x */ echo 1;", ['x'], false];
		yield 'the opening tag alone' => ['<?php /** @var int $x */', ['x'], false];
		yield 'the doc comment and the line before it' => ["<?php\n\n/** @var int \$x */", ['x'], false];
	}

	/**
	 * @param list<string> $variables
	 *
	 * @dataProvider provideDiffs
	 */
	public function testTheDiffGivesTheCode(string $code, array $variables, bool $whole): void
	{
		$removal = self::removal($code);
		$fixed = $removal->without($variables);
		self::assertNotNull($fixed);
		$diff = $removal->diffTo($fixed, $whole);
		self::assertNotNull($diff);
		$patched = (new Patcher())->apply(
			['file' => $code],
			[[new FixedErrorDiff('file', hash('sha256', $code), $diff)]],
		);
		self::assertSame($fixed, $patched['contents']['file']);
	}

	public function testTheSmallestDiffIsPhpstans(): void
	{
		$code = "<?php\n/** @var int \$x */\necho 1;";
		$removal = self::removal($code);

		self::assertNull($removal->diffTo((string) $removal->without(['x']), false));
	}

	private static function removal(string $code, bool $removable = true): HeaderTagRemoval
	{
		$start = (int) strpos($code, '/**');
		$end = (int) strrpos($code, '*/') + 1;

		return new HeaderTagRemoval(
			new HeaderTags(ProjectPackages::of('closed')),
			$code,
			new Doc('', substr_count($code, "\n", 0, $start) + 1, $start, 0, 0, $end, strlen($code)),
			['own' => true],
			$removable,
		);
	}

}
