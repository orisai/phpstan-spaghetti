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
final class HeaderVariableAssignTypeRuleTest extends RuleTestCase
{

	protected function getRule(): Rule
	{
		return self::getContainer()->getByType(HeaderVariableAssignTypeRule::class);
	}

	public function testAnOutputIsCheckedWhereTheFileGoesBackToTheIncluderNotWhereItIsAssigned(): void
	{
		$this->analyse(RuleFixtures::buildOutputs(self::getContainer()->getByType(SummaryStore::class)), []);
	}

	public function testAByReferenceArgumentIsCheckedWithTheOutTypeResolvedForTheCall(): void
	{
		$fixtures = __DIR__ . '/Fixtures/ParamOut';
		$files = [$fixtures . '/page.php', $fixtures . '/part.php'];
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$this->analyse($files, [
			['Variable $s declared by the file header expects string, int assigned.', 9, RuleFixtures::HeaderAssignTip],
			['Variable $s declared by the file header expects string, int assigned.', 13, RuleFixtures::HeaderAssignTip],
		]);
	}

	public function testAnIncludedFileAssigningAHeaderVariableATypeTheHeaderDoesNotAcceptIsReported(): void
	{
		$fixtures = RuleFixtures::HeaderAssign;
		$files = [$fixtures . '/page.php', $fixtures . '/part.php', $fixtures . '/sub.php', $fixtures . '/entry.php'];
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$this->analyse($files, [
			['Variable $count declared by the file header expects int, string assigned.', 11, RuleFixtures::HeaderAssignTip],
			['Variable $title declared by the file header expects string, null assigned.', 14, RuleFixtures::HeaderAssignTip],
			[
				'Variable $items declared by the file header expects list<int>, non-empty-list<\'x\'|int> assigned.',
				16,
				RuleFixtures::HeaderAssignTip,
			],
			['Variable $counter declared by the file header expects int, string assigned.', 18, RuleFixtures::HeaderAssignTip],
			['Variable $count declared by the file header expects int, string assigned.', 19, RuleFixtures::HeaderAssignTip],
			['Variable $count declared by the file header expects int, string|null assigned.', 24, RuleFixtures::HeaderAssignTip],
		]);
	}

	public function testTheDefaultOfAnOptionalInputAssignsTheDeclaredTypeJoinedWithTheDefault(): void
	{
		$fixtures = __DIR__ . '/Fixtures/OptionalDefaults';
		$files = [$fixtures . '/page.php', $fixtures . '/defaults.php'];
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$this->analyse($files, [
			['Variable $wrongCoalesce declared by the file header expects int, int|string assigned.', 22, RuleFixtures::HeaderAssignTip],
			['Variable $wrongTernary declared by the file header expects int, int|string assigned.', 23, RuleFixtures::HeaderAssignTip],
			['Variable $wrongAssignOp declared by the file header expects int, string assigned.', 24, RuleFixtures::HeaderAssignTip],
		]);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return Extension::configs();
	}

}
