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

	/** @var list<string> */
	private array $names = [];

	protected function getRule(): Rule
	{
		return new ReachingProbeRule(self::getContainer()->getByType(OutputFlows::class), $this->names);
	}

	public function testAByReferenceWriteReplacesWhereTheCalleePromisesItAndAddsOtherwise(): void
	{
		require_once self::Fixtures . '/functions.php';
		$this->names = ['sorted', 'matched', 'info', 'promised', 'unpromised', 'ended'];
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

	public function testTheConditionsAndLoopsTheWalkDecidesRemoveTheirDeadWays(): void
	{
		$this->names = ['total', 'known', 'dead'];
		$files = [self::Fixtures . '/decided.php'];
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$this->analyse($files, [
			// The loop over [1, 2] runs: the write before it never reaches the end.
			['$total: 8', 21],
			// is_string() of a PHPDoc string is decided by PHPDoc types only, taken as certain as the project takes them.
			['$known: 13', 21],
			// The arm of if (false) never runs.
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
		return Extension::configs();
	}

}
