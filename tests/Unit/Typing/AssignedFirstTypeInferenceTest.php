<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Typing;

use OriPhpstan\Spaghetti\Summary\SummaryStore;
use PHPStan\Testing\TypeInferenceTestCase;
use Tests\OriPhpstan\Spaghetti\Extension;
use function array_keys;
use function count;

final class AssignedFirstTypeInferenceTest extends TypeInferenceTestCase
{

	private const Fixtures = __DIR__ . '/Fixtures/AssignedFirst';

	private const Files = ['first', 'second', 'conditional', 'template'];

	/**
	 * @return iterable<mixed>
	 */
	public static function provideAsserts(): iterable
	{
		self::build();
		foreach (self::Files as $name) {
			yield from self::gatherAssertTypes(self::Fixtures . '/' . $name . '.php');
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

	public function testANameTheFileAssignsOnEveryPathFirstGivesItNoContextOfItsOwn(): void
	{
		$store = self::build();

		$template = $store->get(self::Fixtures . '/template.php');
		self::assertNotNull($template);
		self::assertSame(['shared'], array_keys($template->entry));
		self::assertSame(1, count($template->contexts));

		$conditional = $store->get(self::Fixtures . '/conditional.php');
		self::assertNotNull($conditional);
		self::assertSame(['shared', 'title'], array_keys($conditional->entry));
		self::assertSame(3, count($conditional->contexts));
	}

	public static function getAdditionalConfigFiles(): array
	{
		return Extension::configs();
	}

	private static function build(): SummaryStore
	{
		$files = [];
		foreach (self::Files as $name) {
			$files[] = self::Fixtures . '/' . $name . '.php';
		}

		$store = self::getContainer()->getByType(SummaryStore::class);
		$store->build($files);

		return $store;
	}

}
