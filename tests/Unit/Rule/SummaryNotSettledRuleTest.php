<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Rule;

use OriPhpstan\Spaghetti\Rule\SummaryNotSettledRule;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

/**
 * @extends RuleTestCase<SummaryNotSettledRule>
 */
final class SummaryNotSettledRuleTest extends RuleTestCase
{

	private const Fixtures = __DIR__ . '/Fixtures/Cycle';

	protected function getRule(): Rule
	{
		return self::getContainer()->getByType(SummaryNotSettledRule::class);
	}

	public function testAFileWhoseSummaryDidNotSettleIsReported(): void
	{
		$files = [self::Fixtures . '/entry.php', self::Fixtures . '/a.php', self::Fixtures . '/b.php'];
		$store = self::getContainer()->getByType(SummaryStore::class);
		$store->build($files);
		$store->putUnsettled([self::Fixtures . '/entry.php']);

		$this->analyse($files, [
			[
				'The variables flowing into and out of this file through includes did not settle; they may be imprecise.',
				1,
				'Each pass over the include graph changed them again; please report the files involved.',
			],
		]);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return [__DIR__ . '/../../../extension.neon'];
	}

}
