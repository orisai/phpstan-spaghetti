<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Rule;

use OriPhpstan\Spaghetti\Rule\HeaderOutputAssignCollector;
use OriPhpstan\Spaghetti\Rule\HeaderOutputCaughtCollector;
use OriPhpstan\Spaghetti\Rule\HeaderOutputEndCollector;
use OriPhpstan\Spaghetti\Rule\HeaderOutputEndRule;
use OriPhpstan\Spaghetti\Rule\HeaderOutputIncludeCollector;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use PhpParser\Node;
use PHPStan\Collectors\Collector;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\OriPhpstan\Spaghetti\Extension;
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
			// The left side of || on line 26 is always false (line 16's strpos() made $input a non-falsy string, PHPStan
			// reports the comparison): its right side always runs, line 25's 'early' never reaches the end. PHPStan's
			// scope still gives int|string there: reported at the end, no write gives the string.
			[
				'Variable $c declared as output by the file header expects int, int|string given at the end of the file.',
				26,
				sprintf(RuleFixtures::OutputTip, 9),
			],
		]);
	}

	public function testUnsetEndsTheWriteBeforeIt(): void
	{
		// unset() on line 6 ends the write on line 5: only line 7's write reaches the end.
		$this->analyse(self::reachingWrites('unset'), [
			[self::endType('gone', 'string', 'float', 'written here'), 7, sprintf(RuleFixtures::OutputTip, 3)],
		]);
	}

	public function testAByReferenceArgumentPhpstanDoesNotWriteBackKeepsTheWriteBeforeIt(): void
	{
		// end() on line 6 takes the array by reference, PHPStan does not write it back: a possible write, line 5 reaches.
		$this->analyse(self::reachingWrites('end'), [
			[self::endType('pointed', 'list<int>', "array{'a'}", 'written here'), 5, sprintf(
				RuleFixtures::OutputTip,
				3,
			)],
		]);
	}

	public function testTheWritesReachingAThrowInALoopAreAskedOnceTheWholeLoopIsFed(): void
	{
		// The throw on line 8 runs before strlen() and the include on lines 12 and 13 in the walk; asked once the walk
		// is done, the include certainly writes $x, so line 11's 'a' never reaches the throw: only line 5's (asked at the
		// throw, before the walk fed them, strlen() might write and the include possibly writes: line 11 was blamed too).
		$files = self::reachingWrites('loop_throw');
		$files[] = RuleFixtures::ReachingWrites . '/loop_throw_inner.php';
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$this->analyse($files, [
			[
				'Variable $x declared as output by the file header expects int, string given at the throw on line 8, written here.',
				5,
				sprintf(RuleFixtures::OutputTip, 3),
			],
		]);
	}

	public function testCoalesceAssignmentKeepsTheWriteBeforeIt(): void
	{
		// The `??=` on line 6 may write: line 5's 1 still reaches; line 6 assigns only 'none'.
		$this->analyse(self::reachingWrites('coalesce'), [
			[self::endType('title', 'string', 'int|string', 'written here'), 5, sprintf(RuleFixtures::OutputTip, 3)],
		]);
	}

	public function testReferenceStaticAndGlobalBindingsAreTheWritesThatReach(): void
	{
		// The binding on line 8 is the last write of $bound (written through $alias on line 9); static and global leave
		// $kept and $shared mixed, which this level accepts: no finding.
		$this->analyse(self::reachingWrites('bindings'), [
			[self::endType('bound', 'string', 'int', 'bound here'), 8, sprintf(RuleFixtures::OutputTip, 3)],
		]);
	}

	public function testAPropertyWriteOnAnUndefinedVariableReachesButDefinednessStaysPhpstans(): void
	{
		// The write through the property reaches the end; whether the output is defined is PHPStan's answer.
		$this->analyse(self::reachingWrites('property'), [
			[
				'Variable $object declared as output by the file header is not defined at the end of the file.',
				5,
				sprintf(RuleFixtures::OutputTip, 3),
			],
		]);
	}

	public function testAnIncludeThatNeverReturnsEndsThePath(): void
	{
		$dir = RuleFixtures::TerminatingInclude;
		$files = [$dir . '/page.php', $dir . '/writes.php', $dir . '/die.php', $dir . '/throws.php'];
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		// require die.php on lines 11 and 18 and throws.php on line 24 never return (exit, a throw): line 10's write is
		// overwritten by line 12's in the core's flow anyway, line 17's 'stopped' reaches the end only through line 18,
		// line 23's only through line 24. The include on line 30 throws into the catch: line 29's write reaches the end.
		$this->analyse($files, [
			[self::endType('row', 'int', 'int|string', 'written here'), 8, sprintf(RuleFixtures::OutputTip, 3)],
			[self::endType('left', 'int', 'int|string', 'written here'), 15, sprintf(RuleFixtures::OutputTip, 4)],
			[self::endType('caught', 'int', 'string', 'written here'), 29, sprintf(RuleFixtures::OutputTip, 6)],
		]);
	}

	public function testNothingAfterAnIncludeThatNeverReturnsIsJudged(): void
	{
		// require die.php on line 7 never returns: the return on line 10 and the end are never reached, line 6's 'early'
		// is judged nowhere.
		$dir = RuleFixtures::TerminatingInclude;
		$files = [$dir . '/page_ends.php', $dir . '/ends.php', $dir . '/die.php'];
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$this->analyse($files, []);
	}

	/**
	 * @return list<string>
	 */
	private static function reachingWrites(string $name): array
	{
		$files = [RuleFixtures::ReachingWrites . '/page_' . $name . '.php', RuleFixtures::ReachingWrites . '/' . $name . '.php'];
		self::getContainer()->getByType(SummaryStore::class)->build($files);

		return $files;
	}

	private static function endType(string $name, string $declared, string $given, string $by): string
	{
		return sprintf(
			'Variable $%s declared as output by the file header expects %s, %s given at the end of the file, %s.',
			$name,
			$declared,
			$given,
			$by,
		);
	}

	public function testAnIncludeThePackageCannotFollowPossiblyWritesEveryOutput(): void
	{
		$dir = RuleFixtures::UnresolvedReach;
		$files = [
			$dir . '/page.php',
			$dir . '/out.php',
			$dir . '/gone.php',
			$dir . '/outside_page.php',
			$dir . '/only.php',
		];
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$expects = 'Variable $%s declared as output by the file header expects int, %s given at the end of the file, %s.';
		$here = 'written here';
		$unresolved = 'possibly written by an include the package cannot follow';
		$also = "• %s\n• An include the package cannot follow on line %d may also have written it.";
		$this->analyse($files, [
			// Not found: the include may define anything, named in the tip of the write giving the type.
			[sprintf($expects, 'gone', 'string', $here), 3, sprintf($also, sprintf(RuleFixtures::OutputTip, 2), 4)],
			// Outside the analysed paths, without outputs: what it does is ignored, no write.
			[sprintf($expects, 'other', 'string', $here), 3, sprintf(RuleFixtures::OutputTip, 2)],
			// No write of the file gives the type: one finding at the first include.
			[sprintf($expects, 'only', 'string', $unresolved), 7, sprintf(
				$also,
				sprintf(RuleFixtures::OutputTip, 5),
				8,
			)],
			// Not discoverable: added to the writes before, $kept's type is right.
			[
				sprintf($expects, 'row', 'null', $here),
				7,
				sprintf(
					"• %s\n• Includes the package cannot follow on lines 8, 10 may also have written it.",
					sprintf(RuleFixtures::OutputTip, 4),
				),
			],
		]);
	}

	public function testAnIncludeIsTheLastWriteOfWhatItsTargetsWrite(): void
	{
		$files = RuleFixtures::includeReachFiles();
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$dir = RuleFixtures::IncludeReach;
		$expects = 'Variable $%s declared as output by the file header expects int, %s given %s, %s.';
		$atEnd = 'at the end of the file';
		$this->analyse($files, [
			// Followed three includes deep, then said to go deeper.
			[
				sprintf(
					$expects,
					'hops',
					'null',
					$atEnd,
					sprintf(
						'written by included file %1$s/hop4.php on line 2 … and deeper, through %1$s/hop3.php on line 2, '
						. 'through %1$s/hop2.php on line 2, through %1$s/hop1.php on line 2',
						$dir,
					),
				),
				4,
				sprintf(RuleFixtures::OutputTip, 2),
			],
			// The include of loop1.php back from loop2.php ends the descent; its line, of no decided type, is not named.
			[
				sprintf(
					$expects,
					'loop',
					'int|null',
					$atEnd,
					sprintf(
						'written by included file %1$s/loop2.php on line 4, through %1$s/loop1.php on line 2',
						$dir,
					),
				),
				4,
				sprintf(RuleFixtures::OutputTip, 2),
			],
			[
				sprintf(
					$expects,
					'deep',
					'null',
					$atEnd,
					sprintf(
						'written by included file %1$s/inner.php on line 2, through %1$s/outer.php on line 2',
						$dir,
					),
				),
				7,
				sprintf(RuleFixtures::OutputTip, 3),
			],
			// Only the line whose write carries the null.
			[
				sprintf(
					$expects,
					'part',
					'int|null',
					$atEnd,
					'written by included file ' . $dir . '/partly.php on line 4',
				),
				7,
				sprintf(RuleFixtures::OutputTip, 3),
			],
			[
				sprintf(
					$expects,
					'row',
					'int|null',
					$atEnd,
					'written by included file ' . $dir . '/fill.php on line 2',
				),
				8,
				sprintf(RuleFixtures::OutputTip, 3),
			],
			[
				sprintf($expects, 'maybe', 'string|null', $atEnd, 'written here'),
				9,
				sprintf(RuleFixtures::OutputTip, 4),
			],
			[
				sprintf(
					$expects,
					'many',
					'int|string',
					$atEnd,
					'written by included file ' . $dir . '/many.php on lines 3, 7, 11 and 1 more',
				),
				9,
				sprintf(RuleFixtures::OutputTip, 4),
			],
			// The unset() on line 4 assigns no type: the decided lines explain the mismatch.
			[
				sprintf(
					$expects,
					'dropped',
					'string|null',
					$atEnd,
					'written by included file ' . $dir . '/dropped.php on lines 2, 5',
				),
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
					'written by included file ' . $dir . '/maybe.php on line 3',
				),
				10,
				sprintf(RuleFixtures::OutputTip, 4),
			],
			[
				sprintf(
					$expects,
					'either',
					'string|false',
					$atEnd,
					sprintf('written by included files %s/fill.php on line 3, %s/either.php on line 2', $dir, $dir),
				),
				12,
				sprintf(RuleFixtures::OutputTip, 5),
			],
			[
				sprintf(
					$expects,
					'row',
					'int|null',
					$atEnd,
					'written by included file ' . $dir . '/fill.php on line 2',
				),
				12,
				sprintf(RuleFixtures::OutputTip, 3),
			],
			[
				sprintf($expects, 'switched', 'string', 'at the return on line 18', 'written here'),
				14,
				sprintf(RuleFixtures::OutputTip, 4),
			],
		]);
	}

	public function testAByReferenceArgumentWithoutAnOutTypeDefinesTheVariable(): void
	{
		// PHPStan defines $info after the call (its write-back of mixed, implicit: not reported), and $maybe only where the
		// call runs; the core agrees (the call's write reaches, no undefined value).
		$files = [RuleFixtures::CreatedByReference . '/page.php', RuleFixtures::CreatedByReference . '/created.php'];
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$this->analyse($files, [
			[
				'Variable $maybe declared as output by the file header might not be defined at the end of the file.',
				9,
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
			self::getContainer()->getByType(HeaderOutputAssignCollector::class),
			self::getContainer()->getByType(HeaderOutputIncludeCollector::class),
			self::getContainer()->getByType(HeaderOutputCaughtCollector::class),
		];
	}

	public function testACatchAroundAnIncludeThatAlwaysThrowsIsReachedWhateverItsClass(): void
	{
		// The summaries know what each target throws (Typing\IncludeEnds) and the core is told the class, but PHPStan's
		// include has an implicit throw point that reaches every catch, and the core keeps the include's throw edge to
		// every catch: the write before each include reaches the end through its catch, also through the catch of
		// LogicException around runtime.php (line 30), the catch of Throwable after exits.php (line 44) and the finally.
		$dir = RuleFixtures::ThrowingInclude;
		$files = [];
		foreach (['page', 'writes', 'runtime', 'logic', 'exits', 'transitive'] as $name) {
			$files[] = $dir . '/' . $name . '.php';
		}

		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$this->analyse($files, [
			[self::endType('matching', 'int', 'string', 'written here'), 13, sprintf(RuleFixtures::OutputTip, 3)],
			[self::endType('supertype', 'int', 'string', 'written here'), 20, sprintf(RuleFixtures::OutputTip, 4)],
			[self::endType('other', 'int', 'string', 'written here'), 27, sprintf(RuleFixtures::OutputTip, 5)],
			[self::endType('any', 'int', 'string', 'written here'), 36, sprintf(RuleFixtures::OutputTip, 6)],
			[self::endType('exited', 'int', 'string', 'written here'), 43, sprintf(RuleFixtures::OutputTip, 7)],
			[self::endType('two', 'int', 'string', 'written here'), 52, sprintf(RuleFixtures::OutputTip, 8)],
			[self::endType('transitive', 'int', 'string', 'written here'), 59, sprintf(RuleFixtures::OutputTip, 9)],
		]);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return Extension::configs();
	}

}
