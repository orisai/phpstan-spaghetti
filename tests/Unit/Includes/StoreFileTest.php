<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Includes;

use OriPhpstan\Spaghetti\Includes\StoreFile;
use PHPUnit\Framework\TestCase;
use Tests\OriPhpstan\Spaghetti\Toolkit\TempDirectory;
use function file_put_contents;
use function mkdir;
use function serialize;
use function str_repeat;
use function substr;
use function unlink;

final class StoreFileTest extends TestCase
{

	public function testARowIsReadFromTheContentsAsFromTheFile(): void
	{
		$long = [str_repeat('x', 100_000)];
		$contents = StoreFile::pack(
			['head' => 1],
			['first' => ['a' => serialize([1]), 'b' => serialize($long)], 'second' => ['a' => serialize([2])]],
		);
		$path = self::path();
		file_put_contents($path, $contents);
		foreach ([StoreFile::ofContents($contents), StoreFile::ofPath($path)] as $store) {
			self::assertNotNull($store);
			self::assertSame(['head' => 1], $store->getHead());
			self::assertSame(['a', 'b'], $store->getKeys('first'));
			self::assertSame([[2], $long, [1]], [
				$store->get('second', 'a'),
				$store->get('first', 'b'),
				$store->get('first', 'a'),
			]);
			self::assertNull($store->get('second', 'b'));
			self::assertNull($store->get('third', 'a'));
			self::assertSame([], $store->getKeys('third'));
		}
	}

	public function testAnOpenFileGivesTheRowsItHeldWhenItIsReplaced(): void
	{
		$path = self::path();
		file_put_contents($path, StoreFile::pack([], ['rows' => ['a' => serialize([1])]]));
		$store = StoreFile::ofPath($path);
		self::assertNotNull($store);
		unlink($path);

		self::assertSame([1], $store->get('rows', 'a'));
	}

	public function testAFileNotWholeIsNone(): void
	{
		$contents = StoreFile::pack(['head' => 1], ['rows' => ['a' => serialize([1])]]);
		$path = self::path();
		self::assertNull(StoreFile::ofPath($path));
		foreach (['', 'a:0:{}', substr($contents, 0, 40), substr($contents, 0, -1), substr(
			$contents,
			0,
			16,
		)] as $part) {
			file_put_contents($path, $part);
			self::assertNull(StoreFile::ofContents($part));
			self::assertNull(StoreFile::ofPath($path));
		}

		$damaged = substr($contents, 0, 16) . str_repeat('?', 30) . substr($contents, 46);
		self::assertNull(StoreFile::ofContents($damaged));
	}

	private static function path(): string
	{
		$directory = TempDirectory::path('store-file');
		mkdir($directory, 0777, true);

		return $directory . '/store.ser';
	}

}
