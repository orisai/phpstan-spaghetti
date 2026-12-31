<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Summary;

use OriPhpstan\Spaghetti\Summary\PageStatements;
use OriPhpstan\Spaghetti\Typing\SeedStatement;
use PhpParser\Node;
use PhpParser\Node\Expr\Include_;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\NodeFinder;
use PHPStan\Parser\Parser;
use PHPStan\Testing\PHPStanTestCase;
use Tests\OriPhpstan\Spaghetti\Extension;
use function array_fill_keys;
use function array_map;
use function assert;
use function strpos;
use function substr;

final class PageStatementsTest extends PHPStanTestCase
{

	private const Enter = ['enter', 'enterMaybe'];

	private const Leave = ['leave', 'leaveMaybe', 'leaveFlags'];

	/**
	 * @return iterable<string, array{string, list<string>, list<string>}> the page, the included files that get
	 *     something of it and the statements left
	 */
	public static function providePages(): iterable
	{
		yield 'after the last include' => [
			'$a = 1; include "a.php"; $b = 2; include "b.php"; $c = 3; foreach ($c as $d) { echo $d; }',
			['a.php', 'b.php'],
			[...self::Enter, '$a = 1;', ...self::include('a'), ...self::Leave, '$b = 2;', ...self::include(
				'b',
			), ...self::Leave, 'end'],
		];

		yield 'after an include that gets nothing' => [
			'$a = 1; include "a.php"; $b = 2; include "outside.php"; $c = 3;',
			['a.php'],
			[...self::Enter, '$a = 1;', ...self::include('a'), ...self::Leave, 'end'],
		];

		yield 'no include that gets anything' => ['$a = 1; include "outside.php"; echo $a;', [], [...self::Enter, 'end']];
		yield 'an include in a loop' => [
			'foreach ([1] as $a) { include "a.php"; $a = 2; } echo $a;',
			['a.php'],
			[...self::Enter, 'foreach ([1] as $a) { include "a.php"; $a = 2; }', 'end'],
		];

		yield 'declarations' => [
			'function f() { return 1; } class C { function m() {} } $a = f(); include "a.php"; function g() {}',
			['a.php'],
			[...self::Enter, '$a = f();', ...self::include('a'), ...self::Leave, 'end'],
		];

		yield 'an include in a declaration after the others' => [
			'include "a.php"; $a = 1; function f($b) { include "b.php"; } $a = 2;',
			['a.php', 'b.php'],
			[...self::Enter, ...self::include(
				'a',
			), ...self::Leave, '$a = 1;', 'function f($b) { include "b.php"; }', 'end'],
		];

		yield 'a class using a trait, whose methods may include' => [
			'$a = 1; class C { use T; } $b = 2;',
			[],
			[...self::Enter, '$a = 1;', 'class C { use T; }', 'end'],
		];

		yield 'a namespace' => [
			'namespace N; use A\B; $a = 1; include "a.php"; $b = 2;',
			['a.php'],
			['use A\B;', ...self::Enter, '$a = 1;', ...self::include('a'), ...self::Leave, 'end'],
		];
	}

	/**
	 * @param list<string> $included
	 * @param list<string> $left
	 *
	 * @dataProvider providePages
	 */
	public function testWhatDecidesWhatTheIncludesGetIsLeft(string $page, array $included, array $left): void
	{
		$code = '<?php ' . $page;
		$parser = self::getContainer()->getService('currentPhpVersionRichParser');
		assert($parser instanceof Parser);
		$nodes = $parser->parseString($code);
		$sites = [];
		foreach ((new NodeFinder())->findInstanceOf($nodes, Include_::class) as $include) {
			foreach (array_fill_keys($included, true) as $file => $_) {
				if (strpos(self::code($code, $include), $file) !== false) {
					$sites[$include->getStartFilePos()] = true;
				}
			}
		}

		$statements = PageStatements::before($nodes, $sites);
		if ($statements[0] instanceof Namespace_) {
			$statements = $statements[0]->stmts;
		}

		self::assertSame($left, array_map(
			static fn (Node $node): string => $node instanceof SeedStatement ? $node->seed : self::code($code, $node),
			$statements,
		));
	}

	/**
	 * @return list<string> an include statement with the marker before it
	 */
	private static function include(string $name): array
	{
		return ['throws', 'include "' . $name . '.php";'];
	}

	private static function code(string $code, Node $node): string
	{
		return substr($code, $node->getStartFilePos(), $node->getEndFilePos() - $node->getStartFilePos() + 1);
	}

	/**
	 * @return list<string>
	 */
	public static function getAdditionalConfigFiles(): array
	{
		return Extension::configs();
	}

}
