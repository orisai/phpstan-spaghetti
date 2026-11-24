<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Spike;

use PHPStan\Rules\Rule;
use PHPStan\Rules\Variables\DefinedVariableRule;
use PHPStan\Testing\RuleTestCase;

/**
 * @extends RuleTestCase<DefinedVariableRule>
 */
final class NativeHeaderRulesTest extends RuleTestCase
{

	protected function getRule(): Rule
	{
		return self::getContainer()->getByType(DefinedVariableRule::class);
	}

	public function testUndefinedVariables(): void
	{
		$this->analyse([__DIR__ . '/Fixtures/NativeHeader/rules.php'], [
			['Variable $undeclared might not be defined.', 4],
			['Undefined variable: $a', 12],
		]);
	}

}
