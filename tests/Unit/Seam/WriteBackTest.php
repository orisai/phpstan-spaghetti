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
 * @extends RuleTestCase<WriteBackProbeRule>
 */
final class WriteBackTest extends RuleTestCase
{

	private const Fixtures = __DIR__ . '/Fixtures/Flow';

	protected function getRule(): Rule
	{
		return new WriteBackProbeRule(self::getContainer()->getByType(OutputFlows::class));
	}

	public function testTheByReferenceWritesPhpstanWritesBackAreTheOnesTheCalleePromises(): void
	{
		require_once self::Fixtures . '/functions.php';
		$files = [self::Fixtures . '/writtenBack.php'];
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		// PHPStan writes back a by-reference argument it models itself (the sort family, array_push() and array_unshift()
		// with a value to add, array_pop(), array_shift(), shuffle(), array_splice(), array_walk() with a closure taking the
		// value by reference): a certain write by the package's ruling. Not end(), reset(), settype(): a possible one.
		$this->analyse($files, [
			['sort($sort): readsArgument, write possible, written back, promised; reaching 6', 6],
			['rsort($rsort): readsArgument, write possible, written back, promised; reaching 8', 8],
			['usort($usort): readsArgument, write possible, written back, promised; reaching 10', 10],
			['uasort($uasort): readsArgument, write possible, written back, promised; reaching 12', 12],
			['uksort($uksort): readsArgument, write possible, written back, promised; reaching 14', 14],
			['asort($asort): readsArgument, write possible, written back, promised; reaching 16', 16],
			['arsort($arsort): readsArgument, write possible, written back, promised; reaching 18', 18],
			['ksort($ksort): readsArgument, write possible, written back, promised; reaching 20', 20],
			['krsort($krsort): readsArgument, write possible, written back, promised; reaching 22', 22],
			['natsort($natsort): readsArgument, write possible, written back, promised; reaching 24', 24],
			['natcasesort($natcasesort): readsArgument, write possible, written back, promised; reaching 26', 26],
			['array_push($push): readsArgument, write possible, written back, promised; reaching 28', 28],
			['array_push($pushAlone): readsArgument, write possible, not written back, not promised; reaching 29, 30', 30],
			['array_unshift($unshift): readsArgument, write possible, written back, promised; reaching 32', 32],
			['array_pop($pop): readsArgument, write possible, written back, promised; reaching 34', 34],
			['array_shift($shift): readsArgument, write possible, written back, promised; reaching 36', 36],
			['shuffle($shuffle): readsArgument, write possible, written back, promised; reaching 38', 38],
			['array_splice($splice): readsArgument, write possible, written back, promised; reaching 40', 40],
			['array_walk($walk): readsArgument, write possible, not written back, not promised; reaching 41, 42', 42],
			['array_walk($walkByReference): readsArgument, write possible, written back, promised; reaching 45', 45],
			['end($end): readsArgument, write possible, not written back, not promised; reaching 48, 49', 49],
			['reset($reset): readsArgument, write possible, not written back, not promised; reaching 50, 51', 51],
			['settype($settype): readsArgument, write possible, not written back, not promised; reaching 52, 53', 53],
			['preg_match($matched): createsVariable, write certain, written back, promised; reaching 55', 55],
			['getimagesize($info): createsVariable, write possible, written back, not promised; reaching 56, 57', 57],
			// A by-reference parameter without an out type defines the variable: no undefined value reaches after it.
			['getimagesize($fresh): createsVariable, write possible, written back, not promised; reaching 58', 58],
			['getimagesize($sometimes): createsVariable, write possible, written back, not promised; reaching 0, 60', 60],
			['spaghettiFlowPromise($promised): createsVariable, write certain, written back, promised; reaching 64', 64],
			['spaghettiFlowNoPromise($unpromised): createsVariable, write possible, written back, not promised; reaching 65, 66', 66],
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
