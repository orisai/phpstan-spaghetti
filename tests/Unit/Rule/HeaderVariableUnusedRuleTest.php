<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Rule;

use OriPhpstan\Spaghetti\Rule\HeaderVariableUnusedRule;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\OriPhpstan\Spaghetti\Extension;

/**
 * @extends RuleTestCase<HeaderVariableUnusedRule>
 */
final class HeaderVariableUnusedRuleTest extends RuleTestCase
{

	private const Fixtures = __DIR__ . '/Fixtures/HeaderReads';

	private const Files = ['page', 'header', 'part', 'hidden', 'by_name'];

	private const Tip = 'The tag can be removed; while it declares the variable, every include site still has to pass it.';

	protected function getRule(): Rule
	{
		return self::getContainer()->getByType(HeaderVariableUnusedRule::class);
	}

	public function testAHeaderVariableNeitherTheFileNorWhatItIncludesReadsIsReported(): void
	{
		$files = [];
		foreach (self::Files as $name) {
			$files[] = self::Fixtures . '/' . $name . '.php';
		}

		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$tip = self::Tip;
		$this->analyse($files, [
			['Variable $hidden declared by the file header is never read by the file or the files it includes.', 4, $tip],
			['Variable $written declared by the file header is never read by the file or the files it includes.', 5, $tip],
			['Variable $unset declared by the file header is never read by the file or the files it includes.', 7, $tip],
			['Variable $absent declared by the file header is never read by the file or the files it includes.', 8, $tip],
		]);
	}

	public function testAReadTwoIncludesDeepCountsOnlyThroughTopLevelIncludes(): void
	{
		$files = [];
		foreach (['page', 'a', 'b', 'c', 'd'] as $name) {
			$files[] = __DIR__ . '/Fixtures/HeaderChain/' . $name . '.php';
		}

		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$this->analyse($files, [
			['Variable $y declared by the file header is never read by the file or the files it includes.', 4, self::Tip],
		]);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return Extension::configs();
	}

}
