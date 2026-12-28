<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Includes;

use Nette\Utils\FileSystem;
use OriPhpstan\Spaghetti\Includes\ExcludedCode;
use PHPStan\Testing\PHPStanTestCase;
use Tests\OriPhpstan\Spaghetti\Extension;
use Tests\OriPhpstan\Spaghetti\Toolkit\TempDirectory;
use function dirname;
use function fclose;
use function fopen;
use function ftruncate;
use function fwrite;
use function memory_get_peak_usage;
use function str_repeat;
use function strlen;

final class ExcludedCodeTest extends PHPStanTestCase
{

	private string $file;

	private ExcludedCode $code;

	protected function setUp(): void
	{
		parent::setUp();
		$this->file = TempDirectory::inProject('excluded-code') . '/excluded.php';
		FileSystem::createDir(dirname($this->file));
		$this->code = self::getContainer()->getByType(ExcludedCode::class);
	}

	protected function tearDown(): void
	{
		FileSystem::delete(dirname($this->file));
		parent::tearDown();
	}

	/**
	 * @return iterable<string, array{string, bool|array{string|null, bool}}>
	 */
	public static function provideCode(): iterable
	{
		yield 'another variable' => ['echo $counted, "count is", $a->count, count($a);', false];
		yield 'in a string' => ['echo "{$count}";', true];
		yield 'in a string, by the older syntax' => ['echo "${count}";', true];
		yield 'in a function' => ['function f() { global $count; }', true];
		yield 'a write' => ['$count = 1;', true];
		yield 'a comment' => ['/* $count */ // $count', false];
		yield '$$' => ['echo $$name;', ['a variable variable', true]];
		yield '${}' => ['echo ${"a" . $b};', ['a variable variable', true]];
		yield 'a key of $GLOBALS' => ['echo $GLOBALS["count"];', true];
		yield '$GLOBALS' => ['echo $GLOBALS[$key];', ['$GLOBALS', true]];
		yield 'compact()' => ['\Compact($names);', ['compact()', true]];
		yield 'compact() as a callable' => ['call_user_func("compact", $names);', ['compact()', true]];
		yield 'extract()' => ['extract($row, EXTR_SKIP);', ['extract()', true]];
		yield 'eval' => ['eval($code);', ['eval', true]];
		yield 'require_once' => ['require_once "a.php";', [null, true]];
		yield 'a name before an include' => ['include "a.php"; eval($code);', ['eval', true]];
		yield 'no PHP' => ['if (', [null, false]];
	}

	/**
	 * @param bool|array{string|null, bool} $expected
	 *
	 * @dataProvider provideCode
	 */
	public function testAUseIsToldByTheTokens(string $code, $expected): void
	{
		FileSystem::write($this->file, '<?php ' . $code);

		self::assertSame($expected, $this->code->mayRead($this->file, 'count'));
	}

	public function testAnEditOfTheFileIsRead(): void
	{
		FileSystem::write($this->file, '<?php echo $count;');
		self::assertTrue($this->code->mayRead($this->file, 'count'));

		FileSystem::write($this->file, '<?php echo $other;');
		self::assertFalse($this->code->mayRead($this->file, 'count'));
	}

	public function testOnlyAFileOfTheAllowedSizeIsRead(): void
	{
		$code = '<?php echo $count; //';
		FileSystem::write($this->file, $code . str_repeat('a', ExcludedCode::MaxSize - strlen($code)));
		self::assertTrue($this->code->mayRead($this->file, 'count'));

		FileSystem::write($this->file, $code . str_repeat('a', ExcludedCode::MaxSize - strlen($code) + 1));
		self::assertSame([null, false], $this->code->mayRead($this->file, 'count'));
	}

	public function testATagIsFoundWhereverItIs(): void
	{
		foreach ([0, 1, 64 * 1_024 - 3, 64 * 1_024 - 1, 64 * 1_024, 200_000] as $before) {
			FileSystem::write($this->file, str_repeat('a', $before));
			self::assertFalse($this->code->hasCode($this->file), $before . ' bytes');

			FileSystem::write($this->file, str_repeat('a', $before) . '<?PHP echo 1;');
			self::assertTrue($this->code->hasCode($this->file), 'after ' . $before . ' bytes');
		}
	}

	public function testAHugeFileTakesNoMemory(): void
	{
		$handle = fopen($this->file, 'w');
		self::assertIsResource($handle);
		fwrite($handle, '<html>');
		ftruncate($handle, 256 * 1_024 * 1_024);
		fclose($handle);

		$peak = memory_get_peak_usage();
		self::assertFalse($this->code->hasCode($this->file));
		self::assertSame([null, false], $this->code->mayRead($this->file, 'count'));
		self::assertLessThan($peak + 2 * 1_024 * 1_024, memory_get_peak_usage());
	}

	public static function getAdditionalConfigFiles(): array
	{
		return Extension::configs();
	}

}
