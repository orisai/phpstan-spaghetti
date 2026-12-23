<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Typing;

use OriPhpstan\Spaghetti\Summary\SummaryStore;
use OriPhpstan\Spaghetti\Typing\OnceFlags;
use PHPStan\Testing\TypeInferenceTestCase;
use Tests\OriPhpstan\Spaghetti\Extension;
use function array_filter;
use function array_keys;
use function array_values;

final class ReadSetTypeInferenceTest extends TypeInferenceTestCase
{

	private const Fixtures = __DIR__ . '/Fixtures/ReadSet';

	private const Files = ['page', 'middle', 'leaf', 'by_name', 'constructs_page', 'constructs', 'call_user_func'];

	/**
	 * @return iterable<mixed>
	 */
	public static function provideAsserts(): iterable
	{
		self::build();
		foreach (['page', 'leaf', 'by_name', 'constructs'] as $name) {
			yield from self::gatherAssertTypes(self::Fixtures . '/' . $name . '.php');
		}
	}

	/**
	 * @param mixed ...$args
	 *
	 * @dataProvider provideAsserts
	 */
	public function testAsserts(string $assertType, string $file, ...$args): void
	{
		$this->assertFileAsserts($assertType, $file, ...$args);
	}

	public function testAFileGetsWhatItOrTheFilesItIncludesMayRead(): void
	{
		$store = self::build();

		self::assertSame(['deep'], self::entryNames($store, 'middle'));
		self::assertSame(['deep'], self::entryNames($store, 'leaf'));
		self::assertSame(['deep', 'middle', 'named', 'unused'], self::entryNames($store, 'by_name'));
	}

	public function testAVariableReadThroughAnyConstructArrives(): void
	{
		self::assertSame(
			[
				'arrow',
				'braced',
				'callback',
				'coalesce',
				'compacted',
				'empty',
				'heredoc',
				'interpolated',
				'isset',
				'reference',
				'used',
			],
			self::entryNames(self::build(), 'constructs'),
		);
	}

	public function testCallUserFuncOfAScopeFunctionGetsEveryVariable(): void
	{
		self::assertContains('unrelated', self::entryNames(self::build(), 'call_user_func'));
	}

	public static function getAdditionalConfigFiles(): array
	{
		return Extension::configs();
	}

	private static function build(): SummaryStore
	{
		$files = [];
		foreach (self::Files as $name) {
			$files[] = self::Fixtures . '/' . $name . '.php';
		}

		$store = self::getContainer()->getByType(SummaryStore::class);
		$store->build($files);

		return $store;
	}

	/**
	 * @return list<string>
	 */
	private static function entryNames(SummaryStore $store, string $name): array
	{
		$summary = $store->get(self::Fixtures . '/' . $name . '.php');
		self::assertNotNull($summary);

		return array_values(array_filter(
			array_keys($summary->entry),
			static fn (string $variable): bool => OnceFlags::fileOf($variable) === null,
		));
	}

}
