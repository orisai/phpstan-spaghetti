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
final class OutputFlowsTest extends RuleTestCase
{

	private const Fixtures = __DIR__ . '/Fixtures/Flow';

	protected function getRule(): Rule
	{
		return new ReachingProbeRule(
			self::getContainer()->getByType(OutputFlows::class),
			['sorted', 'matched', 'info', 'promised', 'unpromised', 'ended'],
		);
	}

	public function testAByReferenceWriteReplacesWhereTheCalleePromisesItAndAddsOtherwise(): void
	{
		require_once self::Fixtures . '/functions.php';
		$files = [self::Fixtures . '/byReference.php'];
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$this->analyse($files, [
			// PHPStan's own model of sort() writes back without an out type: certain by the package's ruling.
			['$sorted: 11', 25],
			// An out type (the signature map's, a parameter-out extension's): certain at the scope tier.
			['$matched: 13', 25],
			// A by-reference parameter without an out type creates the variable but may leave it: possible.
			['$info: 14, 15', 25],
			['$promised: 17', 25],
			['$unpromised: 18, 19', 25],
			// A call that never returns ends its path: the write before it does not reach the end.
			['$ended: 20', 25],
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
		return Extension::configs();
	}

}
