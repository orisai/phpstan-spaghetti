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

/**
 * @extends RuleTestCase<HeaderOutputEndRule>
 */
final class HeaderOutputStopsExplicitMixedRuleTest extends RuleTestCase
{

	protected function getRule(): Rule
	{
		return self::getContainer()->getByType(HeaderOutputEndRule::class);
	}

	public function testAMixedValueIsReportedWithExplicitMixedChecks(): void
	{
		$files = RuleFixtures::stopsFiles();
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$this->analyse($files, [
			[
				'Variable $id declared as output by the file header expects int, mixed given at the throw on line 24, written here.',
				10,
				sprintf(RuleFixtures::OutputTip, 4),
			],
			[
				'Variable $label declared as output by the file header expects string, string|false given at the throw on line 24, written here.',
				11,
				sprintf(RuleFixtures::OutputTip, 5),
			],
			[
				'Variable $count declared as output by the file header expects int, null given at the throw on line 24, written here.',
				23,
				sprintf(RuleFixtures::OutputTip, 6),
			],
		]);
	}

	public function testAByReferenceArgumentWithoutAnOutTypeDefinesTheVariable(): void
	{
		// PHPStan defines $info after the call (its write-back of mixed, implicit: not reported), and $maybe only where the
		// call runs; the core agrees (the call's write reaches, no undefined value).
		$files = [RuleFixtures::CreatedByReference . '/page.php', RuleFixtures::CreatedByReference . '/created.php'];
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$this->analyse($files, [
			[
				'Variable $maybe declared as output by the file header might not be defined at the end of the file.',
				9,
				sprintf(RuleFixtures::OutputTip, 4),
			],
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
		return Extension::configs(__DIR__ . '/checkExplicitMixed.neon');
	}

}
