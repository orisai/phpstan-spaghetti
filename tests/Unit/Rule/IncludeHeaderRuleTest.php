<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Rule;

use OriPhpstan\Spaghetti\Rule\IncludeHeaderRule;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use function strlen;
use function strpos;
use function substr;

/**
 * @extends RuleTestCase<IncludeHeaderRule>
 */
final class IncludeHeaderRuleTest extends RuleTestCase
{

	private const Fixtures = __DIR__ . '/Fixtures/Header';

	protected function getRule(): Rule
	{
		return self::getContainer()->getByType(IncludeHeaderRule::class);
	}

	public function testAnIncludeSitePassingAVariableTheHeaderDoesNotAcceptOrNotDefiningItIsReported(): void
	{
		$files = [self::Fixtures . '/page.php', self::Fixtures . '/other_page.php', self::Fixtures . '/header.php'];
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$workingDirectory = self::getContainer()->getParameter('currentWorkingDirectory');
		self::assertIsString($workingDirectory);
		$fixtures = strpos(self::Fixtures, $workingDirectory . '/') === 0
			? substr(self::Fixtures, strlen($workingDirectory) + 1)
			: self::Fixtures;

		$header = $fixtures . '/header.php';
		$tip = 'The header of the included file declares it on line 2.';
		$this->analyse($files, [
			['Variable $count of included file ' . $header . ' expects int, string given.', 6, $tip],
			['Variable $missing of included file ' . $header . ' is not defined.', 6, $tip],
			['Variable $count of included file ' . $header . ' expects int, string given.', 7, $tip],
			['Variable $missing of included file ' . $header . ' is not defined.', 7, $tip],
			['Variable $maybe of included file ' . $header . ' might not be defined.', 10, $tip],
			['Variable $title of included file ' . $header . ' expects string, string|null given.', 10, $tip],
		]);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return [__DIR__ . '/../../../extension.neon'];
	}

}
