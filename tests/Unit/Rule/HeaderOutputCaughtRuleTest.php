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
use function sprintf;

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
				sprintf(RuleFixtures::OutputTip, 3),
			],
			[
				'Variable $late declared as output by the file header is not defined when the file throws.',
				31,
				sprintf(RuleFixtures::OutputTip, 3),
			],
			[
				'Variable $late declared as output by the file header is not defined when the file throws.',
				39,
				sprintf(RuleFixtures::OutputTip, 3),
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

	public static function getAdditionalConfigFiles(): array
	{
		return [__DIR__ . '/../../../extension.neon'];
	}

}
