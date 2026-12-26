<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Includes;

use OriPhpstan\Spaghetti\Includes\PackedRows;
use PHPUnit\Framework\TestCase;
use function serialize;

final class PackedRowsTest extends TestCase
{

	public function testARowReadsBackHoweverItIsKept(): void
	{
		$rows = new PackedRows(['a' => [1], 'b' => [null]]);
		self::assertSame([1], $rows->get('a'));
		self::assertNull($rows->get('c'));

		$packed = $rows->pack();
		self::assertSame(['a' => serialize([1]), 'b' => serialize([null])], $packed);
		self::assertSame([1], $rows->get('a'));

		$read = new PackedRows([], $packed);
		self::assertSame([null], $read->get('b'));
		self::assertSame([null], $read->get('b'));
		self::assertNull($read->get('c'));
		self::assertEquals($packed, $read->pack());
	}

}
