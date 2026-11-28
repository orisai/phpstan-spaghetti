<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Rule;

use OriPhpstan\Spaghetti\Rule\HeaderOutputEndRule;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use function sprintf;

/**
 * @extends RuleTestCase<HeaderOutputEndRule>
 */
final class HeaderOutputEndRuleTest extends RuleTestCase
{

	protected function getRule(): Rule
	{
		return self::getContainer()->getByType(HeaderOutputEndRule::class);
	}

	public function testEveryPathBackToTheIncluderLeavesEachOutputDefinedWithTheDeclaredType(): void
	{
		$this->analyse(RuleFixtures::buildOutputs(self::getContainer()->getByType(SummaryStore::class)), [
			[
				'Variable $maybe declared as output by the file header might not be defined at the end of the file.',
				13,
				sprintf(RuleFixtures::OutputTip, 4),
			],
			[
				'Variable $wrong declared as output by the file header expects string, string|null given at the end of the file.',
				13,
				sprintf(RuleFixtures::OutputTip, 5),
			],
			[
				'Variable $never declared as output by the file header is not defined at the end of the file.',
				13,
				sprintf(RuleFixtures::OutputTip, 6),
			],
			[
				'Variable $value declared as output by the file header is not defined when the file returns.',
				8,
				sprintf(RuleFixtures::OutputTip, 2),
			],
			[
				'Variable $total declared as output by the file header expects string, int given at the end of the file.',
				6,
				sprintf(RuleFixtures::OutputTip, 4),
			],
		]);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return [__DIR__ . '/../../../extension.neon'];
	}

}
