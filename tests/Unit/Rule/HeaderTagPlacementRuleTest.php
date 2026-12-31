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

	public function testAnOutputAfterADocDeclaringNothingIsInTheHeader(): void
	{
		$fixtures = __DIR__ . '/Fixtures/HeaderByContent';
		$files = [$fixtures . '/page.php', $fixtures . '/output.php'];
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$this->analyse($files, []);
	}

	public function testATagOfAnUnknownNameIsReported(): void
	{
		$tip = 'The tags of this package are @orisai-spaghetti-var-out, @orisai-spaghetti-var-optional and @orisai-spaghetti-var-clobbered.';
		$files = [__DIR__ . '/Fixtures/UnknownTag/page.php'];
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$this->analyse($files, [
			['Unknown PHPDoc tag @orisai-spaghetti-var-optinal.', 5, $tip],
			['Unknown PHPDoc tag @orisai-spaghetti-var.', 8, $tip],
		]);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return Extension::configs();
	}

}
