<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Typing;

use OriPhpstan\Spaghetti\Includes\ConstantTable;
use OriPhpstan\Spaghetti\Summary\SummaryBuilder;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use PHPStan\Testing\TypeInferenceTestCase;
use Tests\OriPhpstan\Spaghetti\Extension;
use function array_map;

final class ResolutionTypeInferenceTest extends TypeInferenceTestCase
{

	private const Files = ['init', 'page', 'Paths', 'parts/a', 'parts/b', 'parts/c', 'parts/d', 'parts/e', 'parts/nested/f'];

	private const Asserting = ['parts/a', 'parts/b', 'parts/c', 'parts/d', 'parts/e', 'parts/nested/f'];

	/**
	 * @return iterable<mixed>
	 */
	public static function provideAsserts(): iterable
	{
		$files = array_map(
			static fn (string $name): string => __DIR__ . '/Fixtures/Resolution/' . $name . '.php',
			self::Files,
		);
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		foreach (self::Asserting as $name) {
			yield from self::gatherAssertTypes(__DIR__ . '/Fixtures/Resolution/' . $name . '.php');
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

	public function testClassConstantsResolveWithoutTheScope(): void
	{
		$files = array_map(
			static fn (string $name): string => __DIR__ . '/Fixtures/Resolution/' . $name . '.php',
			self::Files,
		);
		self::getContainer()->getByType(SummaryStore::class)->build($files);

		self::assertSame(1, self::getContainer()->getByType(SummaryBuilder::class)->getStatistics()['graphRounds']);
		self::assertSame(
			[__DIR__ . '/Fixtures/Resolution/parts/nested'],
			self::getContainer()->getByType(ConstantTable::class)->get('spaghetti\\resolution\\paths::Nested'),
		);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return Extension::configs();
	}

}
