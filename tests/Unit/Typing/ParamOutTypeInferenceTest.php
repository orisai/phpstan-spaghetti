<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Typing;

use OriPhpstan\Spaghetti\Summary\SummaryStore;
use PHPStan\Testing\TypeInferenceTestCase;
use Tests\OriPhpstan\Spaghetti\Extension;

/**
 * PHPStan resolves a conditional or generic @param-out for each call: what the package checks a by-reference write with.
 */
final class ParamOutTypeInferenceTest extends TypeInferenceTestCase
{

	private const Fixtures = __DIR__ . '/../Rule/Fixtures/ParamOut';

	/**
	 * @return iterable<mixed>
	 */
	public static function provideAsserts(): iterable
	{
		self::getContainer()->getByType(SummaryStore::class)->build(
			[self::Fixtures . '/page.php', self::Fixtures . '/part.php'],
		);

		yield from self::gatherAssertTypes(self::Fixtures . '/part.php');
	}

	/**
	 * @param mixed ...$args
	 *
	 * @dataProvider provideAsserts
	 */
	public function testTheOutTypeOfACallIsResolvedFromItsArguments(string $assertType, string $file, ...$args): void
	{
		$this->assertFileAsserts($assertType, $file, ...$args);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return Extension::configs();
	}

}
