<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Rule;

use OriPhpstan\Spaghetti\Rule\HeaderVariableAssignTypeRule;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\OriPhpstan\Spaghetti\Extension;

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
		$fixtures = RuleFixtures::HeaderAssign;
		$tip = RuleFixtures::HeaderAssignTip;
		$files = [$fixtures . '/page.php', $fixtures . '/part.php', $fixtures . '/sub.php', $fixtures . '/entry.php'];
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$this->analyse($files, [
			['Variable $count declared by the file header expects int, string assigned.', 11, $tip],
			['Variable $title declared by the file header expects string, null assigned.', 14, $tip],
			[
				'Variable $items declared by the file header expects list<int>, non-empty-list<\'x\'|int> assigned.',
				16,
				$tip,
			],
			['Variable $counter declared by the file header expects int, string assigned.', 18, $tip],
			['Variable $count declared by the file header expects int, string assigned.', 19, $tip],
			['Variable $count declared by the file header expects int, mixed assigned.', 23, $tip],
			['Variable $count declared by the file header expects int, string|null assigned.', 24, $tip],
		]);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return Extension::configs(__DIR__ . '/checkExplicitMixed.neon');
	}

}
