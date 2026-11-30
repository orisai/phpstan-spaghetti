<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Typing;

use OriPhpstan\Spaghetti\Includes\IncludeGraphBuilder;
use OriPhpstan\Spaghetti\Summary\SummaryBuilder;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use PHPStan\Testing\TypeInferenceTestCase;
use Tests\OriPhpstan\Spaghetti\Extension;
use function array_map;

final class ConditionalTypeInferenceTest extends TypeInferenceTestCase
{

	private const Fixtures = __DIR__ . '/Fixtures/Conditional';

	private const Parts = ['parts/a', 'parts/b', 'parts/once_a', 'parts/once_b'];

	/**
	 * @return iterable<mixed>
	 */
	public static function provideAsserts(): iterable
	{
		self::getContainer()->getByType(SummaryStore::class)->build(
			self::files(['literal', 'variable', 'once', ...self::Parts]),
		);
		foreach (['literal', 'variable', 'once'] as $file) {
			yield from self::gatherAssertTypes(self::Fixtures . '/' . $file . '.php');
		}
	}

	/**
	 * @param mixed ...$args
	 *
	 * @dataProvider provideAsserts
	 */
	public function testAsserts(string $assertType, string $file, ...$args): void
	{
		$this->assertFileAsserts($assertType, $file, ...$args);
	}

	public function testLiteralBranchesResolveWithoutTheScope(): void
	{
		self::getContainer()->getByType(SummaryStore::class)->build(self::files(['literal', 'once', ...self::Parts]));

		self::assertSame(1, self::getContainer()->getByType(SummaryBuilder::class)->getStatistics()['graphRounds']);
	}

	public function testBothBranchesOfAKnownConditionStayTargetsInTheGraph(): void
	{
		$file = self::Fixtures . '/literal.php';
		$targets = null;
		foreach (self::getContainer()->getByType(IncludeGraphBuilder::class)->build([$file])->getSitesIn(
			$file,
		) as $site) {
			if ($site->line === 35) {
				$targets = $site->targets;
			}
		}

		self::assertSame([self::Fixtures . '/parts/a.php', self::Fixtures . '/parts/b.php'], $targets);
	}

	public function testAVariableTargetTakesOneMoreGraphRound(): void
	{
		self::getContainer()->getByType(SummaryStore::class)->build(self::files(['variable', ...self::Parts]));

		self::assertSame(2, self::getContainer()->getByType(SummaryBuilder::class)->getStatistics()['graphRounds']);
	}

	/**
	 * @param list<string> $names
	 * @return list<string>
	 */
	private static function files(array $names): array
	{
		return array_map(static fn (string $name): string => self::Fixtures . '/' . $name . '.php', $names);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return Extension::configs();
	}

}
