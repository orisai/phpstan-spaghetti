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
use const PHP_VERSION_ID;

/**
 * @extends RuleTestCase<HeaderOutputEndRule>
 */
final class HeaderOutputCaughtRuleTest extends RuleTestCase
{

	protected function getRule(): Rule
	{
		return self::getContainer()->getByType(HeaderOutputEndRule::class);
	}

	public function testAThrowIsAStoppingPointUnlessACatchOfAnEnclosingTryAcceptsItsClass(): void
	{
		$files = RuleFixtures::caughtFiles();
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$this->analyse($files, [
			[
				'Variable $late declared as output by the file header is not defined when the file throws.',
				7,
				RuleFixtures::OutputTip,
			],
			[
				'Variable $late declared as output by the file header is not defined when the file throws.',
				31,
				RuleFixtures::OutputTip,
			],
			[
				'Variable $late declared as output by the file header is not defined when the file throws.',
				39,
				RuleFixtures::OutputTip,
			],
		]);
	}

	public function testAThrowExpressionAtTheTopLevelIsAStoppingPoint(): void
	{
		if (PHP_VERSION_ID < 80_000) {
			self::markTestSkipped('A throw expression needs PHP 8.0.');
		}

		$files = [RuleFixtures::ThrowExpression . '/page.php', RuleFixtures::ThrowExpression . '/throws.php'];
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$message = 'Variable $label declared as output by the file header expects int, string given when the file throws, written here.';
		$tip = RuleFixtures::OutputTip;
		$this->analyse($files, [
			[$message, 6, $tip],
			[$message, 8, $tip],
			[$message, 12, $tip],
			// Line 7 made $input non-null: the throw on line 25 never runs, PHPStan's walk visits it; no finding there.
		]);
	}

	public function testAStoppingPointPhpDocTypesProveDeadIsNoneWhereTheProjectTakesThemAsCertain(): void
	{
		// !is_string() of the header's string is false by PHPDoc types: the throw on line 8 never runs.
		$files = [RuleFixtures::DeadStops . '/page.php', RuleFixtures::DeadStops . '/dead.php'];
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$this->analyse($files, []);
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

	public static function getAdditionalConfigFiles(): array
	{
		return Extension::configs();
	}

}
