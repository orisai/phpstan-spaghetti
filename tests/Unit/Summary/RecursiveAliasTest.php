<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Summary;

use OriPhpstan\Spaghetti\Summary\SummaryStore;
use OriPhpstan\Spaghetti\Summary\TypeDescriptions;
use PHPStan\Testing\PHPStanTestCase;
use Tests\OriPhpstan\Spaghetti\Extension;
use function class_exists;

final class RecursiveAliasTest extends PHPStanTestCase
{

	private const Fixtures = __DIR__ . '/Fixtures/Recursive';

	public function testARecursiveAliasKeepsOneDescriptionAcrossIncludes(): void
	{
		if (!class_exists('PHPStan\Type\RecursiveType')) {
			self::markTestSkipped('PHPStan has no recursive types.');
		}

		$files = [];
		foreach (['page', 'a', 'b', 'c'] as $name) {
			$files[] = self::Fixtures . '/' . $name . '.php';
		}

		$store = self::getContainer()->getByType(SummaryStore::class);
		$store->build($files);
		$descriptions = self::getContainer()->getByType(TypeDescriptions::class);
		$a = $store->get(self::Fixtures . '/a.php');
		self::assertNotNull($a);
		$description = $a->entry['config'][0];
		self::assertNotSame('mixed', $description);
		self::assertSame($description, $descriptions->describe($descriptions->resolve($description)));
		self::assertSame($description, $a->outputs['result'][0]);
		foreach (['b', 'c'] as $name) {
			$summary = $store->get(self::Fixtures . '/' . $name . '.php');
			self::assertNotNull($summary);
			self::assertSame($description, $summary->entry['config'][0], $name);
			self::assertCount(1, $summary->contexts, $name);
		}
	}

	public static function getAdditionalConfigFiles(): array
	{
		return Extension::configs(self::Fixtures . '/recursive.neon');
	}

}
