<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Seam;

use OriPhpstan\Spaghetti\Rule\HeaderOutputEndCollector;
use OriPhpstan\Spaghetti\Seam\Effects\OutputFlows;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use PhpParser\Node;
use PHPStan\Collectors\Collector;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\OriPhpstan\Spaghetti\Extension;

/**
 * @extends RuleTestCase<ReachingProbeRule>
 */
final class OutputFlowsNativeTypesTest extends RuleTestCase
{

	protected function getRule(): Rule
	{
		return new ReachingProbeRule(self::getContainer()->getByType(OutputFlows::class), ['total', 'known', 'dead']);
	}

	public function testADecisionOnlyPhpDocTypesMakeKeepsBothWaysWhereTheProjectDoesNotTakeThemAsCertain(): void
	{
		$files = [__DIR__ . '/Fixtures/Flow/decided.php'];
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$this->analyse($files, [
			['$total: 8', 21],
			// treatPhpDocTypesAsCertain: false, as PHPStan then reports no always-true is_string(): either way may run.
			['$known: 11, 13', 21],
			['$dead: 16', 21],
		]);
	}

	/**
	 * @return list<Collector<Node, mixed>>
	 */
	protected function getCollectors(): array
	{
		return [self::getContainer()->getByType(HeaderOutputEndCollector::class)];
	}

	public static function getAdditionalConfigFiles(): array
	{
		return Extension::configs(__DIR__ . '/nativeTypes.neon');
	}

}
