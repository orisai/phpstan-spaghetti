<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Typing;

use OriPhpstan\Spaghetti\Summary\SummaryStore;
use PHPStan\Testing\TypeInferenceTestCase;
use Tests\OriPhpstan\Spaghetti\Extension;
use function array_map;

final class HeaderTypeInferenceTest extends TypeInferenceTestCase
{

	private const Files = [
		'page',
		'other_page',
		'header',
		'header_on_echo',
		'header_on_assignment',
		'header_on_other_assignment',
		'header_on_namespace',
		'header_before_namespace',
	];

	private const Asserting = [
		'other_page',
		'header',
		'header_on_echo',
		'header_on_assignment',
		'header_on_other_assignment',
		'header_on_namespace',
		'header_before_namespace',
	];

	/**
	 * @return iterable<mixed>
	 */
	public static function provideAsserts(): iterable
	{
		$files = array_map(
			static fn (string $name): string => __DIR__ . '/Fixtures/Header/' . $name . '.php',
			self::Files,
		);
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		foreach (self::Asserting as $name) {
			yield from self::gatherAssertTypes(__DIR__ . '/Fixtures/Header/' . $name . '.php');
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
