<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Typing;

use OriPhpstan\Spaghetti\Summary\SummaryStore;
use PHPStan\Testing\TypeInferenceTestCase;
use Tests\OriPhpstan\Spaghetti\Extension;

final class OptionalTypeInferenceTest extends TypeInferenceTestCase
{

	private const Fixtures = __DIR__ . '/Fixtures/Optional';

	private const Shapes = __DIR__ . '/Fixtures/OptionalShapes';

	/**
	 * @return iterable<mixed>
	 */
	public static function provideAsserts(): iterable
	{
		self::getContainer()->getByType(SummaryStore::class)->build(
			[self::Fixtures . '/page.php', self::Fixtures . '/init.php'],
		);

		yield from self::gatherAssertTypes(self::Fixtures . '/init.php');
		yield from self::gatherAssertTypes(self::Fixtures . '/page.php');

		self::getContainer()->getByType(SummaryStore::class)->build(
			[self::Shapes . '/page.php', self::Shapes . '/shapes.php'],
		);

		yield from self::gatherAssertTypes(self::Shapes . '/shapes.php');
		yield from self::gatherAssertTypes(self::Shapes . '/page.php');
	}

	/**
	 * @param mixed ...$args
	 *
	 * @dataProvider provideAsserts
	 */
	public function testADefaultedOptionalInputHasTheDeclaredTypeWithTheDefaultsInTheFileAndAfterTheInclude(
		string $assertType,
		string $file,
		...$args
	): void
	{
		$this->assertFileAsserts($assertType, $file, ...$args);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return Extension::configs();
	}

}
