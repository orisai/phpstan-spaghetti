<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Rule;

use OriPhpstan\Spaghetti\Rule\HeaderOutputAssignCollector;
use OriPhpstan\Spaghetti\Rule\HeaderOutputCaughtCollector;
use OriPhpstan\Spaghetti\Rule\HeaderOutputEndCollector;
use OriPhpstan\Spaghetti\Rule\HeaderOutputEndRule;
use OriPhpstan\Spaghetti\Rule\HeaderOutputIncludeCollector;
use OriPhpstan\Spaghetti\Rule\HeaderOutputThrowCollector;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use PhpParser\Node;
use PHPStan\Collectors\Collector;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use function sprintf;
use const PHP_VERSION_ID;

/**
 * @extends RuleTestCase<HeaderOutputEndRule>
 */
final class HeaderOutputReachRuleTest extends RuleTestCase
{

	protected function getRule(): Rule
	{
		return self::getContainer()->getByType(HeaderOutputEndRule::class);
	}

	public function testOnlyTheWritesThatReachTheStoppingPointAreReported(): void
	{
		$files = RuleFixtures::reachFiles();
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$this->analyse($files, [
			[
				'Variable $row declared as output by the file header expects int, int|null given at the return on line 31, written here.',
				18,
				sprintf(RuleFixtures::OutputTip, 3),
			],
			[
				'Variable $over declared as output by the file header expects int, int|null given at the return on line 31, written here.',
				23,
				sprintf(RuleFixtures::OutputTip, 4),
			],
			[
				'Variable $passed declared as output by the file header expects int, string given at the return on line 31, written here.',
				26,
				sprintf(RuleFixtures::OutputTip, 6),
			],
			[
				'Variable $looped declared as output by the file header expects int, int|string given at the return on line 31, written here.',
				34,
				sprintf(RuleFixtures::OutputTip, 5),
			],
		]);
	}

	public function testAWriteBeforeAThrowExpressionInItsStatementReachesTheThrow(): void
	{
		if (PHP_VERSION_ID < 80_000) {
			self::markTestSkipped('A throw expression needs PHP 8.0.');
		}

		$files = [RuleFixtures::ThrowWrites . '/page.php', RuleFixtures::ThrowWrites . '/writes.php'];
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$expects = 'Variable $%s declared as output by the file header expects %s, %s given at the throw on line %d, written here.';
		$this->analyse($files, [
			[sprintf($expects, 'row', 'DateTimeImmutable', 'false', 14), 13, sprintf(RuleFixtures::OutputTip, 4)],
			// $b = strpos() may not run before the throw: the write before it still reaches; $a's does not.
			[sprintf($expects, 'b', 'int', 'int|false', 17), 15, sprintf(RuleFixtures::OutputTip, 6)],
			[sprintf($expects, 'a', 'int', 'int<0, max>|false', 17), 16, sprintf(RuleFixtures::OutputTip, 5)],
			[sprintf($expects, 'b', 'int', 'int|false', 17), 16, sprintf(RuleFixtures::OutputTip, 6)],
			[sprintf($expects, 'm', 'int', 'false', 19), 19, sprintf(RuleFixtures::OutputTip, 7)],
			[sprintf($expects, 't', 'int', 'false', 24), 24, sprintf(RuleFixtures::OutputTip, 8)],
			// A write on one side of || is added to the writes before it.
			[
				'Variable $c declared as output by the file header expects int, int|string given at the end of the file, written here.',
				25,
				sprintf(RuleFixtures::OutputTip, 9),
			],
		]);
	}

	public function testAnIncludeThePackageCannotFollowPossiblyWritesEveryOutput(): void
	{
		$dir = RuleFixtures::UnresolvedReach;
		$files = [$dir . '/page.php', $dir . '/out.php', $dir . '/gone.php', $dir . '/outside_page.php'];
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$expects = 'Variable $%s declared as output by the file header expects int, %s given at the end of the file, %s.';
		$here = 'written here';
		$unresolved = 'possibly written by an include the package cannot follow';
		$this->analyse($files, [
			// Not found: the include may define anything.
			[sprintf($expects, 'gone', 'string', $here), 3, sprintf(RuleFixtures::OutputTip, 2)],
			[sprintf($expects, 'gone', 'string', $unresolved), 4, sprintf(RuleFixtures::OutputTip, 2)],
			// Outside the analysed paths, without outputs: what it does is ignored, no write.
			[sprintf($expects, 'other', 'string', $here), 3, sprintf(RuleFixtures::OutputTip, 2)],
			// Not discoverable: added to the writes before, $kept's type is right.
			[sprintf($expects, 'row', 'null', $here), 7, sprintf(RuleFixtures::OutputTip, 4)],
			[sprintf($expects, 'row', 'null', $unresolved), 8, sprintf(RuleFixtures::OutputTip, 4)],
			[sprintf($expects, 'row', 'null', $unresolved), 10, sprintf(RuleFixtures::OutputTip, 4)],
		]);
	}

	public function testAnIncludeIsTheLastWriteOfWhatItsTargetsWrite(): void
	{
		$files = RuleFixtures::includeReachFiles();
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$fill = RuleFixtures::IncludeReach . '/fill.php';
		$byInclude = RuleFixtures::OutputTip . ' The line of the write is in the included %s.';
		$expects = 'Variable $%s declared as output by the file header expects int, %s given %s, %s.';
		$atEnd = 'at the end of the file';
		$this->analyse($files, [
			[
				sprintf($expects, 'row', 'int|null', $atEnd, 'written by included file ' . $fill),
				8,
				sprintf($byInclude, 3, 'file'),
			],
			[
				sprintf($expects, 'maybe', 'string|null', $atEnd, 'written here'),
				9,
				sprintf(RuleFixtures::OutputTip, 4),
			],
			[
				sprintf($expects, 'cond', 'string', 'at the return on line 11', 'written here'),
				10,
				sprintf(RuleFixtures::OutputTip, 3),
			],
			[
				sprintf(
					$expects,
					'maybe',
					'string|null',
					$atEnd,
					'written by included file ' . RuleFixtures::IncludeReach . '/maybe.php',
				),
				10,
				sprintf($byInclude, 4, 'file'),
			],
			[
				sprintf(
					$expects,
					'either',
					'string|false',
					$atEnd,
					'written by included files ' . $fill . ', ' . RuleFixtures::IncludeReach . '/either.php',
				),
				12,
				sprintf($byInclude, 5, 'files'),
			],
			[
				sprintf($expects, 'row', 'int|null', $atEnd, 'written by included file ' . $fill),
				12,
				sprintf($byInclude, 3, 'file'),
			],
			[
				sprintf($expects, 'switched', 'string', 'at the return on line 18', 'written here'),
				14,
				sprintf(RuleFixtures::OutputTip, 4),
			],
		]);
	}

	/**
	 * @return list<Collector<Node, mixed>>
	 */
	protected function getCollectors(): array
	{
		return [
			self::getContainer()->getByType(HeaderOutputEndCollector::class),
			self::getContainer()->getByType(HeaderOutputThrowCollector::class),
			self::getContainer()->getByType(HeaderOutputAssignCollector::class),
			self::getContainer()->getByType(HeaderOutputIncludeCollector::class),
			self::getContainer()->getByType(HeaderOutputCaughtCollector::class),
		];
	}

	public static function getAdditionalConfigFiles(): array
	{
		return [__DIR__ . '/../../../extension.neon'];
	}

}
