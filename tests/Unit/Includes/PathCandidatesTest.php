<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Includes;

use OriPhpstan\Spaghetti\Includes\PathCandidates;
use PHPUnit\Framework\TestCase;

/**
 * @group windows
 */
final class PathCandidatesTest extends TestCase
{

	/**
	 * @return iterable<string, array{string, list<string>, list<string>}>
	 */
	public static function provideWindowsPaths(): iterable
	{
		yield 'a directory and a path' => ['C:\\app\\src/../part.php', ['.'], ['C:\\app\\part.php']];
		yield 'a drive' => ['d:/lib/part.php', ['.'], ['d:\\lib\\part.php']];
		yield 'from the working directory' => ['..\part.php', ['.'], ['C:\\part.php']];
		yield 'from the working directory with slashes' => ['./sub/part.php', ['.'], ['C:\\web\\sub\\part.php']];
		yield 'by the include path' => [
			'sub\part.php',
			['.', 'lib', 'D:\\shared'],
			[
				'C:\\web\\sub\\part.php',
				'C:\\web\\lib\\sub\\part.php',
				'D:\\shared\\sub\\part.php',
				'C:\\app\\src\\sub\\part.php',
				'C:\\web\\sub\\part.php',
			],
		];

		yield 'an archive' => ['phar://C:/app/a.phar/part.php', ['.'], ['phar://C:\\app\\a.phar\\part.php']];
		yield 'no path' => ['', ['.'], []];
	}

	/**
	 * @param list<string> $includePath
	 * @param list<string> $expected
	 *
	 * @dataProvider provideWindowsPaths
	 */
	public function testWindows(string $path, array $includePath, array $expected): void
	{
		self::assertSame($expected, PathCandidates::of($path, 'C:\\app\\src', 'C:\\web', $includePath, '\\'));
	}

	/**
	 * @return iterable<string, array{string, list<string>, list<string>}>
	 */
	public static function providePaths(): iterable
	{
		yield 'absolute' => ['/app/src/../part.php', ['.'], ['/app/part.php']];
		yield 'from the working directory' => ['../part.php', ['.'], ['/part.php']];
		yield 'by the include path' => [
			'part.php',
			['.', 'lib', '/shared'],
			['/web/part.php', '/web/lib/part.php', '/shared/part.php', '/app/src/part.php', '/web/part.php'],
		];

		yield 'a backslash in a name' => ['sub\part.php', ['.'], ['/web/sub\part.php', '/app/src/sub\part.php']];
		yield 'a backslash in an absolute path' => ['/app/sub\part.php', ['.'], ['/app/sub\part.php']];
	}

	/**
	 * @param list<string> $includePath
	 * @param list<string> $expected
	 *
	 * @dataProvider providePaths
	 */
	public function testOtherSystems(string $path, array $includePath, array $expected): void
	{
		self::assertSame($expected, PathCandidates::of($path, '/app/src', '/web', $includePath, '/'));
	}

}
