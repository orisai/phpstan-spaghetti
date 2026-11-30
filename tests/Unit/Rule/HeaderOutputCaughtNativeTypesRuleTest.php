<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Rule;

use OriPhpstan\Spaghetti\Rule\HeaderOutputAssignCollector;
use OriPhpstan\Spaghetti\Rule\HeaderOutputCaughtCollector;
use OriPhpstan\Spaghetti\Rule\HeaderOutputEndCollector;
use OriPhpstan\Spaghetti\Rule\HeaderOutputEndRule;
use OriPhpstan\Spaghetti\Rule\HeaderOutputIncludeCollector;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use PhpParser\Node;
use PHPStan\Collectors\Collector;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\OriPhpstan\Spaghetti\Extension;
use function sprintf;
use const PHP_VERSION_ID;

/**
 * @extends RuleTestCase<HeaderOutputEndRule>
 */
final class HeaderOutputCaughtNativeTypesRuleTest extends RuleTestCase
{

	protected function getRule(): Rule
	{
		return self::getContainer()->getByType(HeaderOutputEndRule::class);
	}

	public function testAThrowOnlyPhpDocTypesProveDeadIsAStoppingPointWherePhpDocTypesAreNotCertain(): void
	{
		$files = [RuleFixtures::DeadStops . '/page.php', RuleFixtures::DeadStops . '/dead.php'];
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$this->analyse($files, [
			[
				'Variable $label declared as output by the file header expects int, string given at the throw on line 8, written here.',
				6,
				sprintf(RuleFixtures::OutputTip, 4),
			],
		]);
	}

	public function testAThrowNativeTypesProveDeadIsNoStoppingPoint(): void
	{
		if (PHP_VERSION_ID < 80_000) {
			self::markTestSkipped('A throw expression needs PHP 8.0.');
		}

		// Line 7's ?? leaves $input non-null natively too: the throw on line 25 never runs either way.
		$files = [RuleFixtures::ThrowExpression . '/page.php', RuleFixtures::ThrowExpression . '/throws.php'];
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$message = 'Variable $label declared as output by the file header expects int, string given at the throw on line %d, written here.';
		$tip = sprintf(RuleFixtures::OutputTip, 4);
		$this->analyse($files, [
			[sprintf($message, 7), 6, $tip],
			[sprintf($message, 9), 8, $tip],
			[sprintf($message, 13), 12, $tip],
		]);
	}

	/**
	 * @return list<Collector<Node, mixed>>
	 */
	protected function getCollectors(): array
	{
		return [
			self::getContainer()->getByType(HeaderOutputEndCollector::class),
			self::getContainer()->getByType(HeaderOutputAssignCollector::class),
			self::getContainer()->getByType(HeaderOutputIncludeCollector::class),
			self::getContainer()->getByType(HeaderOutputCaughtCollector::class),
		];
	}

	public static function getAdditionalConfigFiles(): array
	{
		return Extension::configs(__DIR__ . '/nativeTypes.neon');
	}

}
