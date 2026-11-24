<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Spike;

use PHPStan\Testing\TypeInferenceTestCase;

final class NativeHeaderTypeTest extends TypeInferenceTestCase
{

	/**
	 * @return iterable<mixed>
	 */
	public static function provideAsserts(): iterable
	{
		foreach ([
			'one_variable',
			'several_variables',
			'separate_docs',
			'after_declare',
			'before_declare',
			'after_inline_html',
			'in_namespace',
			'on_first_statement',
			'overrides_assigned',
			'followed_by_use',
			'in_function',
			'maybe_at_top_level',
		] as $fixture) {
			yield from self::gatherAssertTypes(__DIR__ . '/Fixtures/NativeHeader/' . $fixture . '.php');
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

}
