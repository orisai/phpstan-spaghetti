<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Spike\VariableResolver;

use PHPStan\Testing\TypeInferenceTestCase;

final class VariableResolverSeedingTest extends TypeInferenceTestCase
{

	/**
	 * @return iterable<mixed>
	 */
	public static function provideAsserts(): iterable
	{
		yield from self::gatherAssertTypes(__DIR__ . '/Fixtures/target.php');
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
		return [__DIR__ . '/variableResolver.neon'];
	}

}
