<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Typing;

use OriPhpstan\Spaghetti\Summary\SummaryStore;
use PHPStan\Testing\TypeInferenceTestCase;
use Tests\OriPhpstan\Spaghetti\Extension;
use function is_file;

/**
 * A variable one included file defines and a later include of the same includer reads, the includer never naming it.
 */
final class LaterIncludeTypeInferenceTest extends TypeInferenceTestCase
{

	private const Fixtures = __DIR__ . '/Fixtures/Later';

	/**
	 * @return iterable<mixed>
	 */
	public static function provideAsserts(): iterable
	{
		$files = [];
		foreach (['', 'hop_', 'maybe_', 'once_', 'write_'] as $prefix) {
			foreach (['main', 'a', 'b', 'c'] as $name) {
				if (is_file(self::Fixtures . '/' . $prefix . $name . '.php')) {
					$files[] = self::Fixtures . '/' . $prefix . $name . '.php';
				}
			}
		}

		self::getContainer()->getByType(SummaryStore::class)->build($files);

		foreach (['b', 'hop_c', 'maybe_b', 'once_b', 'write_c'] as $name) {
			yield from self::gatherAssertTypes(self::Fixtures . '/' . $name . '.php');
		}
	}

	/**
	 * @param mixed ...$args
	 *
	 * @dataProvider provideAsserts
	 */
	public function testALaterIncludeSeesWhatAnEarlierOneDefined(string $assertType, string $file, ...$args): void
	{
		$this->assertFileAsserts($assertType, $file, ...$args);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return Extension::configs();
	}

}
