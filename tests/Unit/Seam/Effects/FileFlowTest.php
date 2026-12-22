<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Seam\Effects;

use LogicException;
use OriPhpstan\Spaghetti\Seam\Effects\FileFlow;
use PhpParser\ParserFactory;
use PhpParser\PhpVersion;
use PHPUnit\Framework\TestCase;
use WeakReference;
use function array_values;

/**
 * The parse holds its file flow on the enter marker, so the flow holds the statements weakly: the parse is freed without
 * the cycle collector, which PHPStan turns off.
 */
final class FileFlowTest extends TestCase
{

	public function testTheFlowDoesNotKeepItsParse(): void
	{
		$stmts = (new ParserFactory())->createForVersion(PhpVersion::fromComponents(8, 4))->parse(
			'<?php $a = 1; echo $a;',
		);
		self::assertNotNull($stmts);
		$flow = new FileFlow(array_values($stmts), [], null);
		$first = WeakReference::create($stmts[0]);
		unset($stmts);

		self::assertNull($first->get());
		$this->expectException(LogicException::class);
		$this->expectExceptionMessage('the parse of this file flow was freed');
		$flow->effects();
	}

}
