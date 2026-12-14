<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Rule;

use OriPhpstan\Spaghetti\Rule\HeaderOutputTagRule;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\OriPhpstan\Spaghetti\Extension;

/**
 * @extends RuleTestCase<HeaderOutputTagRule>
 */
final class HeaderOutputTagRuleTest extends RuleTestCase
{

	private const Tip = 'Declare an output of the included file as @orisai-spaghetti-var-out Type $name.';

	protected function getRule(): Rule
	{
		return self::getContainer()->getByType(HeaderOutputTagRule::class);
	}

	public function testAnOutputTagWithoutATypeAndAVariableIsReportedOnItsLine(): void
	{
		$this->analyse(RuleFixtures::buildOutputs(self::getContainer()->getByType(SummaryStore::class)), [
			['PHPDoc tag @orisai-spaghetti-var-out has invalid value ($nothing): it needs a type and a variable.', 3, self::Tip],
			['PHPDoc tag @orisai-spaghetti-var-out has invalid value (int): it needs a type and a variable.', 4, self::Tip],
		]);
	}

	public function testAnOutputTypeNamingAnUnknownClassOrUnresolvableIsReportedAsPhpstanReportsAVarTag(): void
	{
		$fixtures = __DIR__ . '/Fixtures/OutputTags';
		$files = [$fixtures . '/page.php', $fixtures . '/unknown.php'];
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$this->analyse($files, [
			[
				'PHPDoc tag @orisai-spaghetti-var-out for variable $ghost contains unknown class Unknown\Klass.',
				3,
				'Learn more at https://phpstan.org/user-guide/discovering-symbols',
			],
			['PHPDoc tag @orisai-spaghetti-var-out for variable $odd contains unresolvable type.', 4],
		]);
	}

	public function testAnOptionalInputTagIsCheckedAsAnOutputTag(): void
	{
		$files = RuleFixtures::optionalFiles();
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$this->analyse($files, [
			[
				'PHPDoc tag @orisai-spaghetti-var-optional has invalid value ($nothing): it needs a type and a variable.',
				2,
				'Declare an optional input of the included file as @orisai-spaghetti-var-optional Type $name.',
			],
			[
				'PHPDoc tag @orisai-spaghetti-var-optional for variable $ghost contains unknown class Unknown\Thing.',
				2,
				'Learn more at https://phpstan.org/user-guide/discovering-symbols',
			],
		]);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return Extension::configs();
	}

}
