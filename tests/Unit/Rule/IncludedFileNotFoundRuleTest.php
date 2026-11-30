<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Rule;

use OriPhpstan\Spaghetti\Rule\IncludedFileNotFoundRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\OriPhpstan\Spaghetti\Extension;

/**
 * @extends RuleTestCase<IncludedFileNotFoundRule>
 */
final class IncludedFileNotFoundRuleTest extends RuleTestCase
{

	protected function getRule(): Rule
	{
		return self::getContainer()->getByType(IncludedFileNotFoundRule::class);
	}

	public function testAnIncludeOfAMissingFileIsReported(): void
	{
		$this->analyse([__DIR__ . '/Fixtures/Missing/script.php'], [
			['Included file missing.php does not exist.', 3, 'A failed include emits a warning and gives false; the script continues.'],
			[
				'Included file gone.php may not exist: the path may name it.',
				5,
				'A failed include emits a warning and gives false; the script continues.',
			],
			['Included file sub/missing.php does not exist.', 6, 'A failed require is a fatal error: the script ends here.'],
		]);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return Extension::configs();
	}

}
