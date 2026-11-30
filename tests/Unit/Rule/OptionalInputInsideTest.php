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
final class OptionalInputInsideTest extends RuleTestCase
{

	protected function getRule(): Rule
	{
		return self::getContainer()->getByType(DefinedVariableRule::class);
	}

	public function testAnUnguardedReadOfAnOptionalInputIsPossiblyUndefinedAndAGuardedOneIsClean(): void
	{
		$files = RuleFixtures::optionalFiles();
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$this->analyse($files, [
			['Variable $title might not be defined.', 3],
		]);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return Extension::configs();
	}

}
