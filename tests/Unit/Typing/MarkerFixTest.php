<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Typing;

use OriPhpstan\Spaghetti\Summary\SummaryStore;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\OriPhpstan\Spaghetti\Extension;
use function array_map;

/**
 * @extends RuleTestCase<FixtureFixRule>
 */
final class MarkerFixTest extends RuleTestCase
{

	private const Fixtures = __DIR__ . '/Fixtures/Fix';

	private const Files = ['page', 'part', 'template', 'no_newline', 'header_only', 'namespaced'];

	protected function getRule(): Rule
	{
		return new FixtureFixRule();
	}

	/**
	 * @return iterable<array{string}>
	 */
	public static function provideFiles(): iterable
	{
		foreach (self::Files as $name) {
			yield [$name];
		}
	}

	/**
	 * @dataProvider provideFiles
	 */
	public function testFixesPrintTheSourceWithoutMarkers(string $name): void
	{
		self::getContainer()->getByType(SummaryStore::class)->build(array_map(
			static fn (string $file): string => self::Fixtures . '/' . $file . '.php',
			self::Files,
		));

		$this->fix(self::Fixtures . '/' . $name . '.php', self::Fixtures . '/expected/' . $name . '.php');
	}

	public static function getAdditionalConfigFiles(): array
	{
		return Extension::configs();
	}

}
