<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Typing;

use OriPhpstan\Spaghetti\Summary\SummaryStore;
use OriPhpstan\Spaghetti\Typing\UnreachableAfterMarkerRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\OriPhpstan\Spaghetti\Extension;

/**
 * @extends RuleTestCase<UnreachableAfterMarkerRule>
 */
final class UnreachableAfterMarkerRuleTest extends RuleTestCase
{

	private const Fixtures = __DIR__ . '/Fixtures/Unreachable';

	protected function getRule(): Rule
	{
		return self::getContainer()->getByType(UnreachableAfterMarkerRule::class);
	}

	public function testTheStatementAfterTheMarkersIsReported(): void
	{
		$files = [self::Fixtures . '/page.php', self::Fixtures . '/ends.php', self::Fixtures . '/last.php', self::Fixtures . '/plain.php'];
		self::getContainer()->getByType(SummaryStore::class)->build($files);

		$this->analyse([self::Fixtures . '/page.php'], [
			['Unreachable statement - code above always terminates.', 6],
			['Unreachable statement - code above always terminates.', 10],
		]);
		$this->analyse([self::Fixtures . '/last.php', self::Fixtures . '/plain.php'], []);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return Extension::configs();
	}

}
