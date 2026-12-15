<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Rule;

use OriPhpstan\Spaghetti\Rule\HeaderVariableAssignTypeRule;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\OriPhpstan\Spaghetti\Extension;
use function sprintf;

/**
 * @extends RuleTestCase<HeaderVariableAssignTypeRule>
 */
final class HeaderVariableAssignTypeImplicitMixedRuleTest extends RuleTestCase
{

	protected function getRule(): Rule
	{
		return self::getContainer()->getByType(HeaderVariableAssignTypeRule::class);
	}

	public function testTheDefaultOfAnOptionalInputAssignsTheDeclaredTypeNotTheMixedOfItsRead(): void
	{
		$fixtures = __DIR__ . '/Fixtures/OptionalDefaults';
		$tip = RuleFixtures::HeaderAssignTip;
		$files = [$fixtures . '/page.php', $fixtures . '/defaults.php'];
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$this->analyse($files, [
			['Variable $wrongCoalesce declared by the file header expects int, int|string assigned.', 22, sprintf(
				$tip,
				9,
			)],
			['Variable $wrongTernary declared by the file header expects int, int|string assigned.', 23, sprintf(
				$tip,
				10,
			)],
			['Variable $wrongAssignOp declared by the file header expects int, string assigned.', 24, sprintf(
				$tip,
				11,
			)],
			['Variable $unguarded declared by the file header expects int, mixed assigned.', 25, sprintf($tip, 12)],
		]);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return Extension::configs(__DIR__ . '/checkImplicitMixed.neon');
	}

}
