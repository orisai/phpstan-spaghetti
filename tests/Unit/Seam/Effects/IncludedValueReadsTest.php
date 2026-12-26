<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Seam\Effects;

use OriPhpstan\Spaghetti\Seam\Effects\IncludedValueReadsFactory;
use OriPhpstan\Trace\Facts\ControlFlow;
use PhpParser\Node\Expr\Include_;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PHPStan\Testing\PHPStanTestCase;
use Tests\OriPhpstan\Spaghetti\Extension;
use function array_fill_keys;
use function count;
use function implode;

final class IncludedValueReadsTest extends PHPStanTestCase
{

	/**
	 * @return iterable<string, array{string, bool}>
	 */
	public static function provideBodies(): iterable
	{
		yield 'nothing assigned' => ["include 'a.php';", true];
		yield 'a name of the list' => ["\$known = 1; include 'a.php';", true];
		yield 'another name' => ["\$other = 1; include 'a.php';", false];
		yield 'another name after' => ["include 'a.php'; \$other = 1;", true];
		yield 'after in the statement' => ["f(include 'a.php', \$other = 1);", true];
		yield 'the value of the include' => ["\$other = include 'a.php';", true];
		yield 'later in the loop' => ["while (f()) { include 'a.php'; \$other = 1; }", false];
		yield 'later in the outer loop' => [
			"foreach (f() as \$known) { while (f()) { include 'a.php'; } \$other = 1; }",
			false,
		];

		yield 'after the loop' => ["while (f()) { include 'a.php'; } \$other = 1;", true];
		yield 'on a path that returns' => ["if (f()) { \$other = 1; return; } include 'a.php';", true];
		yield 'another include before' => ["include 'b.php'; include 'a.php';", false];
		yield 'a write by name before' => ["extract(f()); include 'a.php';", false];
		yield 'a reference after' => ["include 'a.php'; \$other = &\$known;", false];
		yield 'goto' => ["back: include 'a.php'; \$other = 1; if (f()) { goto back; }", false];
	}

	/**
	 * @dataProvider provideBodies
	 */
	public function testWhetherTheBodyAssignsOnlyKnownNamesBeforeAnInclude(string $body, bool $expected): void
	{
		$code = '<?php ' . $body;
		$nodes = (new ParserFactory())->createForNewestSupportedVersion()->parse($code) ?? [];
		$includes = (new NodeFinder())->findInstanceOf($nodes, Include_::class);
		$include = $includes[count($includes) - 1];
		[$reads] = self::getContainer()->getByType(IncludedValueReadsFactory::class)->ofFile($nodes, [null]);

		self::assertSame($expected, $reads->assignsOnly($include, array_fill_keys(['known'], true)));
	}

	public function testNamesAssignedOnlyAfterTheIncludeNeedNoReachingWrites(): void
	{
		$lines = ["include 'a.php';"];
		for ($i = 0; $i < 50; $i++) {
			$lines[] = "\$v$i = 1; if (\$v$i) { include 'b.php'; }";
		}

		$nodes = (new ParserFactory())->createForNewestSupportedVersion()->parse(
			'<?php ' . implode("\n", $lines),
		) ?? [];
		[$reads] = self::getContainer()->getByType(IncludedValueReadsFactory::class)->ofFile($nodes, [null]);
		$computed = ControlFlow::reachingComputed();
		foreach ((new NodeFinder())->findInstanceOf($nodes, Include_::class) as $index => $include) {
			self::assertSame($index === 0, $reads->assignsOnly($include, []));
		}

		self::assertSame($computed, ControlFlow::reachingComputed());
	}

	/**
	 * @return list<string>
	 */
	public static function getAdditionalConfigFiles(): array
	{
		return Extension::configs();
	}

}
