<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Includes;

use OriPhpstan\Spaghetti\Includes\PackedRows;
use OriPhpstan\Spaghetti\Includes\StoreFile;
use PHPUnit\Framework\TestCase;
use function serialize;

final class PackedRowsTest extends TestCase
{

	public function testARowReadsBackHoweverItIsKept(): void
	{
		$rows = new PackedRows(['a' => [1], 'b' => [2]]);
		self::assertSame([[1], null], [$rows->get('a'), $rows->get('c')]);

		$packed = $rows->pack();
		self::assertSame(['a' => serialize([1]), 'b' => serialize([2])], $packed);
		self::assertSame([[1], null], [$rows->get('a'), $rows->get('c')]);

		/** @var PackedRows<array<int>> $read */
		$read = new PackedRows([], StoreFile::ofContents(StoreFile::pack([], ['rows' => $packed])), 'rows');
		self::assertSame([[2], [2], null], [$read->get('b'), $read->get('b'), $read->get('c')]);
		self::assertSame(['b' => serialize([2])], $read->pack());
	}

}
