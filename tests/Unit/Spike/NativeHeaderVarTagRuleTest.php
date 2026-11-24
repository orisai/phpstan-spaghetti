<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Spike;

use PHPStan\Rules\PhpDoc\WrongVariableNameInVarTagRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

/**
 * @extends RuleTestCase<WrongVariableNameInVarTagRule>
 */
final class NativeHeaderVarTagRuleTest extends RuleTestCase
{

	protected function getRule(): Rule
	{
		return self::getContainer()->getByType(WrongVariableNameInVarTagRule::class);
	}

	public function testAHeaderVariableExistsOnlyAtTheTopLevel(): void
	{
		$this->analyse([__DIR__ . '/Fixtures/NativeHeader/rules.php'], [
			['Variable $a in PHPDoc tag @var does not exist.', 12],
		]);
	}

}
