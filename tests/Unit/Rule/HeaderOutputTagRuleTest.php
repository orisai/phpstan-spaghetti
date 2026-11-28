<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Rule;

use OriPhpstan\Spaghetti\Rule\HeaderOutputTagRule;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

/**
 * @extends RuleTestCase<HeaderOutputTagRule>
 */
final class HeaderOutputTagRuleTest extends RuleTestCase
{

	private const Tip = 'Declare an output of the included file as @var-out Type $name.';

	protected function getRule(): Rule
	{
		return self::getContainer()->getByType(HeaderOutputTagRule::class);
	}

	public function testAnOutputTagWithoutATypeAndAVariableIsReportedOnItsLine(): void
	{
		$this->analyse(RuleFixtures::buildOutputs(self::getContainer()->getByType(SummaryStore::class)), [
			['PHPDoc tag @var-out has invalid value ($nothing): it needs a type and a variable.', 3, self::Tip],
			['PHPDoc tag @phpstan-var-out has invalid value (int): it needs a type and a variable.', 4, self::Tip],
		]);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return [__DIR__ . '/../../../extension.neon'];
	}

}
