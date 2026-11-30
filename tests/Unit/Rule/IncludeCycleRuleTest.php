<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Rule;

use OriPhpstan\Spaghetti\Rule\IncludeCycleRule;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\OriPhpstan\Spaghetti\Extension;

/**
 * @extends RuleTestCase<IncludeCycleRule>
 */
final class IncludeCycleRuleTest extends RuleTestCase
{

	private const Fixtures = __DIR__ . '/Fixtures/Cycle';

	private const Tip = 'A plain include runs the file again each time, so the cycle repeats until a condition stops it.'
		. ' Its files are not analysed with the variables of their include sites; use include_once or require_once if the file should run once.';

	protected function getRule(): Rule
	{
		return self::getContainer()->getByType(IncludeCycleRule::class);
	}

	public function testACycleOfPlainIncludesIsReported(): void
	{
		$files = [self::Fixtures . '/entry.php', self::Fixtures . '/a.php', self::Fixtures . '/b.php'];
		self::getContainer()->getByType(SummaryStore::class)->build($files);

		$this->analyse($files, [
			['File b.php is included in a cycle of plain includes (a.php, b.php).', 5, self::Tip],
			['File a.php is included in a cycle of plain includes (a.php, b.php).', 3, self::Tip],
		]);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return Extension::configs();
	}

}
