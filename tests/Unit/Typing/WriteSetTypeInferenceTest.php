<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Typing;

use OriPhpstan\Spaghetti\Summary\SummaryStore;
use PHPStan\Testing\TypeInferenceTestCase;
use Tests\OriPhpstan\Spaghetti\Extension;
use function array_keys;
use function assert;
use function sort;

final class WriteSetTypeInferenceTest extends TypeInferenceTestCase
{

	private const Fixtures = __DIR__ . '/Fixtures/WriteSet';

	/**
	 * @return iterable<mixed>
	 */
	public static function provideAsserts(): iterable
	{
		self::build();

		yield from self::gatherAssertTypes(self::Fixtures . '/page.php');
		yield from self::gatherAssertTypes(self::Fixtures . '/top.php');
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

	public function testTheExitHoldsWhatTheFileMayWriteAndWhatWasDefinedOnEntry(): void
	{
		$summary = self::build()->get(self::Fixtures . '/tests.php');
		assert($summary !== null);
		$exits = [];
		foreach ($summary->contexts as $result) {
			assert($result['exit'] !== null);
			$names = array_keys($result['exit']);
			sort($names);
			$exits[] = $names;
		}

		sort($exits);
		self::assertSame([
			[
				'appended',
				'byReference',
				'caught',
				'foreachValue',
				'global',
				'listed',
				'nestedWritten',
				'offset',
				'static',
				'unset',
			],
			[
				'appended',
				'byReference',
				'caught',
				'foreachValue',
				'global',
				'listed',
				'nestedWritten',
				'nullable',
				'offset',
				'static',
				'unset',
			],
		], $exits);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return Extension::configs();
	}

	private static function build(): SummaryStore
	{
		$store = self::getContainer()->getByType(SummaryStore::class);
		$store->build([
			self::Fixtures . '/page.php',
			self::Fixtures . '/top.php',
			self::Fixtures . '/tests.php',
			self::Fixtures . '/nested.php',
		]);

		return $store;
	}

}
