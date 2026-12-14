<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Rule;

use OriPhpstan\Spaghetti\Rule\HeaderTagPlacementRule;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\OriPhpstan\Spaghetti\Extension;
use function sprintf;

/**
 * @extends RuleTestCase<HeaderTagPlacementRule>
 */
final class HeaderTagPlacementRuleTest extends RuleTestCase
{

	protected function getRule(): Rule
	{
		return self::getContainer()->getByType(HeaderTagPlacementRule::class);
	}

	public function testAnOutputOrOptionalTagOutsideTheHeaderIsReportedAndIgnored(): void
	{
		$files = RuleFixtures::stopsFiles();
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$message = 'PHPDoc tag @%s is only read in the file\'s header doc block; here it is ignored.';
		$this->analyse($files, [
			[sprintf($message, 'orisai-spaghetti-var-out'), 4],
			[sprintf($message, 'orisai-spaghetti-var-out'), 9],
			[sprintf($message, 'orisai-spaghetti-var-optional'), 11],
		]);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return Extension::configs();
	}

}
