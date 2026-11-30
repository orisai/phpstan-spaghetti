<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Typing;

use OriPhpstan\Spaghetti\Summary\SummaryStore;
use PHPStan\Testing\TypeInferenceTestCase;
use Tests\OriPhpstan\Spaghetti\Extension;

final class ScopeEdgeTypeInferenceTest extends TypeInferenceTestCase
{

	private const Fixtures = __DIR__ . '/Fixtures/ScopeEdge';

	/**
	 * @return iterable<mixed>
	 */
	public static function provideAsserts(): iterable
	{
		self::getContainer()->getByType(SummaryStore::class)->build([
			self::Fixtures . '/page.php',
			self::Fixtures . '/partly_missing.php',
			self::Fixtures . '/parts/a.php',
			self::Fixtures . '/parts/b.php',
			self::Fixtures . '/parts/leaf.php',
		]);

		foreach (['page', 'partly_missing', 'parts/a', 'parts/b', 'parts/leaf'] as $file) {
			yield from self::gatherAssertTypes(self::Fixtures . '/' . $file . '.php');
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

	public static function getAdditionalConfigFiles(): array
	{
		return Extension::configs();
	}

}
