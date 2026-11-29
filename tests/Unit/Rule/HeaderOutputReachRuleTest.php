<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Rule;

use OriPhpstan\Spaghetti\Rule\HeaderOutputAssignCollector;
use OriPhpstan\Spaghetti\Rule\HeaderOutputCaughtCollector;
use OriPhpstan\Spaghetti\Rule\HeaderOutputEndCollector;
use OriPhpstan\Spaghetti\Rule\HeaderOutputEndRule;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use PhpParser\Node;
use PHPStan\Collectors\Collector;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use function sprintf;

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

	/**
	 * @return list<Collector<Node, mixed>>
	 */
	protected function getCollectors(): array
	{
		return [
			self::getContainer()->getByType(HeaderOutputEndCollector::class),
			self::getContainer()->getByType(HeaderOutputAssignCollector::class),
			self::getContainer()->getByType(HeaderOutputCaughtCollector::class),
		];
	}

	public static function getAdditionalConfigFiles(): array
	{
		return [__DIR__ . '/../../../extension.neon'];
	}

}
