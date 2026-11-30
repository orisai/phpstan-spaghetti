<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Typing;

use OriPhpstan\Spaghetti\Summary\SummaryStore;
use PHPStan\Testing\TypeInferenceTestCase;
use Tests\OriPhpstan\Spaghetti\Extension;
use function array_map;

final class ScopeTypeInferenceTest extends TypeInferenceTestCase
{

	private const Files = ['Renderer', 'template', 'uses_global'];

	private const Asserting = ['Renderer', 'template', 'uses_global'];

	/**
	 * @return iterable<mixed>
	 */
	public static function provideAsserts(): iterable
	{
		$files = array_map(
			static fn (string $name): string => __DIR__ . '/Fixtures/Scope/' . $name . '.php',
			self::Files,
		);
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		foreach (self::Asserting as $name) {
			yield from self::gatherAssertTypes(__DIR__ . '/Fixtures/Scope/' . $name . '.php');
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
