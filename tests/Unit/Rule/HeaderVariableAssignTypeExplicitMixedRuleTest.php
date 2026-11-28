<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Rule;

use OriPhpstan\Spaghetti\Rule\HeaderVariableAssignTypeRule;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use function sprintf;

/**
 * @extends RuleTestCase<HeaderVariableAssignTypeRule>
 */
final class HeaderVariableAssignTypeExplicitMixedRuleTest extends RuleTestCase
{

	protected function getRule(): Rule
	{
		return self::getContainer()->getByType(HeaderVariableAssignTypeRule::class);
	}

	public function testAMixedValueIsReportedWithCheckExplicitMixedAndPhpDocTypesCountWhenNotCertain(): void
	{
		$fixtures = HeaderVariableAssignTypeRuleTest::Fixtures;
		$tip = HeaderVariableAssignTypeRuleTest::Tip;
		$files = [$fixtures . '/page.php', $fixtures . '/part.php', $fixtures . '/sub.php', $fixtures . '/entry.php'];
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$this->analyse($files, [
			['Variable $count declared by the file header expects int, string assigned.', 11, sprintf($tip, 3)],
			['Variable $title declared by the file header expects string, null assigned.', 14, sprintf($tip, 5)],
			[
				'Variable $items declared by the file header expects list<int>, non-empty-list<\'x\'|int> assigned.',
				16,
				sprintf($tip, 6),
			],
			['Variable $counter declared by the file header expects int, string assigned.', 18, sprintf($tip, 8)],
			['Variable $count declared by the file header expects int, string assigned.', 19, sprintf($tip, 3)],
			['Variable $count declared by the file header expects int, mixed assigned.', 23, sprintf($tip, 3)],
			['Variable $count declared by the file header expects int, string|null assigned.', 24, sprintf($tip, 3)],
		]);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return [__DIR__ . '/../../../extension.neon', __DIR__ . '/checkExplicitMixed.neon'];
	}

}
