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
			['Variable $s declared by the file header expects string, int assigned.', 9, sprintf(
				RuleFixtures::HeaderAssignTip,
				6,
			)],
			['Variable $s declared by the file header expects string, int assigned.', 13, sprintf(
				RuleFixtures::HeaderAssignTip,
				6,
			)],
		]);
	}

	public function testAnIncludedFileAssigningAHeaderVariableATypeTheHeaderDoesNotAcceptIsReported(): void
	{
		$fixtures = RuleFixtures::HeaderAssign;
		$files = [$fixtures . '/page.php', $fixtures . '/part.php', $fixtures . '/sub.php', $fixtures . '/entry.php'];
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$this->analyse($files, [
			['Variable $count declared by the file header expects int, string assigned.', 11, sprintf(
				RuleFixtures::HeaderAssignTip,
				3,
			)],
			['Variable $title declared by the file header expects string, null assigned.', 14, sprintf(
				RuleFixtures::HeaderAssignTip,
				5,
			)],
			[
				'Variable $items declared by the file header expects list<int>, non-empty-list<\'x\'|int> assigned.',
				16,
				sprintf(RuleFixtures::HeaderAssignTip, 6),
			],
			['Variable $counter declared by the file header expects int, string assigned.', 18, sprintf(
				RuleFixtures::HeaderAssignTip,
				8,
			)],
			['Variable $count declared by the file header expects int, string assigned.', 19, sprintf(
				RuleFixtures::HeaderAssignTip,
				3,
			)],
			['Variable $count declared by the file header expects int, string|null assigned.', 24, sprintf(
				RuleFixtures::HeaderAssignTip,
				3,
			)],
		]);
	}

	public function testTheDefaultOfAnOptionalInputAssignsTheDeclaredTypeJoinedWithTheDefault(): void
	{
		$fixtures = __DIR__ . '/Fixtures/OptionalDefaults';
		$files = [$fixtures . '/page.php', $fixtures . '/defaults.php'];
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$this->analyse($files, [
			['Variable $wrongCoalesce declared by the file header expects int, int|string assigned.', 22, sprintf(
				RuleFixtures::HeaderAssignTip,
				9,
			)],
			['Variable $wrongTernary declared by the file header expects int, int|string assigned.', 23, sprintf(
				RuleFixtures::HeaderAssignTip,
				10,
			)],
			['Variable $wrongAssignOp declared by the file header expects int, string assigned.', 24, sprintf(
				RuleFixtures::HeaderAssignTip,
				11,
			)],
		]);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return Extension::configs();
	}

}
