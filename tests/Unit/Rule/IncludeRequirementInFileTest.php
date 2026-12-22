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
final class IncludeRequirementInFileTest extends RuleTestCase
{

	protected function getRule(): Rule
	{
		return self::getContainer()->getByType(DefinedVariableRule::class);
	}

	public function testAReadReportedAtTheIncludeSitesIsReportedInTheIncludedFileToo(): void
	{
		$files = RuleFixtures::requiresFiles();
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$this->analyse($files, [
			['Variable $needed might not be defined.', 2],
			['Variable $gone might not be defined.', 3],
			['Variable $undefinedInPage might not be defined.', 4],
			['Variable $project might not be defined.', 6],
			['Variable $item might not be defined.', 14],
		]);
	}

	public function testEveryReadTheFileMayFindUndefinedIsReportedInIt(): void
	{
		$dir = __DIR__ . '/Fixtures/RequiresOwn';
		$files = [];
		foreach (
			[
				'page',
				'unset',
				'unsetMaybe',
				'assignedMaybe',
				'argued',
				'arguedThrough',
				'unresolved',
				'extracted',
				'offset',
				'property',
			] as $name
		) {
			$files[] = $dir . '/' . $name . '.php';
		}

		self::getContainer()->getByType(SummaryStore::class)->build($files);
		// Passing the variable or its offset by value, writing its property, an unresolved include and an extract() do not
		// define it, the file's own unset() leaves it undefined.
		$this->analyse($files, [
			['Variable $name might not be defined.', 2],
			['Variable $title might not be defined.', 2],
			['Variable $cleared might not be defined.', 3],
			['Variable $extracted might not be defined.', 3],
			['Variable $found might not be defined.', 3],
			['Variable $object might not be defined.', 3],
			['Variable $passed might not be defined.', 4],
			['Variable $codes might not be defined.', 5],
			['Variable $passed might not be defined.', 5],
			['Variable $codes might not be defined.', 6],
			['Variable $object might not be defined.', 6],
			['Variable $settings might not be defined.', 6],
			['Variable $codes might not be defined.', 7],
			['Variable $name might not be defined.', 7],
			['Variable $title might not be defined.', 7],
		]);
	}

	public function testAVariableTheHeaderDeclaresIsNotReportedInTheIncludedFile(): void
	{
		$files = RuleFixtures::requiresPartlyFiles();
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		// partly.php's header declares $declared; it assigns $always on every path before reading it.
		$this->analyse($files, [
			['Variable $byName might not be defined.', 3],
			['Variable $property might not be defined.', 4],
			['Variable $property might not be defined.', 5],
			['Variable $passed might not be defined.', 6],
			['Variable $byVariable might not be defined.', 6],
			['Variable $passed might not be defined.', 7],
			['Variable $found might not be defined.', 9],
			['Variable $extracted might not be defined.', 11],
			['Variable $assigned might not be defined.', 12],
			['Variable $offset might not be defined.', 13],
			['Variable $written might not be defined.', 14],
			['Variable $included might not be defined.', 15],
			['Variable $assigned might not be defined.', 17],
		]);
	}

	public function testAReadNotReportedAtTheIncludeSitesIsReportedInTheIncludedFile(): void
	{
		$files = RuleFixtures::requiresDefinedFiles();
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$this->analyse($files, [
			['Variable $first might not be defined.', 2],
			['Variable $needed might not be defined.', 2],
			['Variable $cleared might not be defined.', 6],
			['Variable $first might not be defined.', 7],
			['Variable $optional might not be defined.', 7],
			['Variable $jumped might not be defined.', 8],
			['Variable $maybe might not be defined.', 8],
			['Variable $known might not be defined.', 10],
			['Variable $unknown might not be defined.', 11],
			['Variable $listed might not be defined.', 21],
			['Variable $referenced might not be defined.', 22],
			['Variable $static might not be defined.', 23],
			['Variable $global might not be defined.', 24],
			['Variable $captured might not be defined.', 25],
			['Variable $matches might not be defined.', 26],
			['Variable $looped might not be defined.', 27],
			['Variable $caught might not be defined.', 28],
		]);
	}

	public function testAnArgumentsVariableIsReportedInTheFileWhereItIsNotReportedAtTheSite(): void
	{
		$files = [RuleFixtures::RequiresDefined . '/page_arguments.php', RuleFixtures::RequiresDefined . '/arguments.php'];
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$registered = self::getContainer()->getParameter('cliArgumentsVariablesRegistered') === true;
		$this->analyse($files, $registered ? [] : [['Variable $argv might not be defined.', 6]]);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return Extension::configs();
	}

}
