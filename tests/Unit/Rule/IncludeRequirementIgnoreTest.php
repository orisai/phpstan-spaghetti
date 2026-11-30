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

	public static function getAdditionalConfigFiles(): array
	{
		return Extension::configs();
	}

}
