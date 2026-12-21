<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Rule;

use OriPhpstan\Spaghetti\Summary\SummaryStore;
use PHPStan\Rules\Rule;
use PHPStan\Rules\Variables\DefinedVariableRule;
use PHPStan\Testing\RuleTestCase;
use Tests\OriPhpstan\Spaghetti\Extension;

/**
 * @extends RuleTestCase<DefinedVariableRule>
 */
final class IncludeRequirementIgnoreTest extends RuleTestCase
{

	protected function getRule(): Rule
	{
		return self::getContainer()->getByType(DefinedVariableRule::class);
	}

	public function testAReadReportedAtTheIncludeSitesIsNotReportedInTheIncludedFile(): void
	{
		$files = RuleFixtures::requiresFiles();
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$this->analyse($files, [
			['Variable $undefinedInPage might not be defined.', 4],
			['Variable $gone might not be defined.', 3],
			['Variable $project might not be defined.', 6],
		]);
	}

	public function testOnlyAReadARequirementLeavesUndefinedIsNotReportedInTheIncludedFile(): void
	{
		$dir = __DIR__ . '/Fixtures/RequiresOwn';
		$files = [];
		foreach (['page', 'unset', 'unsetMaybe', 'assignedMaybe', 'argued'] as $name) {
			$files[] = $dir . '/' . $name . '.php';
		}

		self::getContainer()->getByType(SummaryStore::class)->build($files);
		// The first read of each file is a requirement, and argued.php's second, as passing it to a function by value
		// writes nothing; the later ones of the other files see what the file itself did.
		$this->analyse($files, [
			['Variable $cleared might not be defined.', 3],
			['Variable $name might not be defined.', 7],
			['Variable $title might not be defined.', 7],
		]);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return Extension::configs();
	}

}
