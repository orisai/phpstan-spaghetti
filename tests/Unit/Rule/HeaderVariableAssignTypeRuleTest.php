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
final class HeaderVariableAssignTypeRuleTest extends RuleTestCase
{

	protected function getRule(): Rule
	{
		return self::getContainer()->getByType(HeaderVariableAssignTypeRule::class);
	}

	public function testAnAssignmentOfAnOutputIsCheckedAgainstItsOutType(): void
	{
		$tip = RuleFixtures::OutputTip;
		$this->analyse(RuleFixtures::buildOutputs(self::getContainer()->getByType(SummaryStore::class)), [
			['Variable $total declared as output by the file header expects string, int<0, max> assigned.', 7, sprintf(
				$tip,
				4,
			)],
			['Variable $result declared as output by the file header expects int, string assigned.', 8, sprintf(
				$tip,
				3,
			)],
			[
				'Variable $wrong declared as output by the file header expects string, string|null assigned.',
				13,
				sprintf($tip, 5),
			],
		]);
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

	public static function getAdditionalConfigFiles(): array
	{
		return [__DIR__ . '/../../../extension.neon'];
	}

}
