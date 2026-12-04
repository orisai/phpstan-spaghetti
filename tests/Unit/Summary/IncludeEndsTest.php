<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Summary;

use OriPhpstan\Spaghetti\Summary\SummaryStore;
use PHPStan\Testing\PHPStanTestCase;
use Tests\OriPhpstan\Spaghetti\Extension;
use Tests\OriPhpstan\Spaghetti\Unit\Rule\RuleFixtures;
use function array_map;
use function array_values;
use function sort;

final class IncludeEndsTest extends PHPStanTestCase
{

	public function testASummaryKeepsHowEveryPathOfAFileThatNeverReturnsEnds(): void
	{
		$names = [
			'runtime', 'logic', 'exits', 'transitive', 'rethrow', 'any', 'mixed', 'caught', 'either', 'context',
			'contexts', 'returns', 'writes', 'page', 'all',
		];
		$files = array_map(
			static fn (string $name): string => RuleFixtures::ThrowingInclude . '/' . $name . '.php',
			$names,
		);
		$store = self::getContainer()->getByType(SummaryStore::class);
		$store->build($files);
		$ends = [];
		foreach ($names as $name) {
			$summary = $store->get(RuleFixtures::ThrowingInclude . '/' . $name . '.php');
			self::assertNotNull($summary, $name);
			$ends[$name] = [$summary->includeType, $summary->ends];
		}

		self::assertSame([
			'runtime' => ['never', ['RuntimeException']],
			'logic' => ['never', ['LogicException']],
			'exits' => ['never', ['']],
			'transitive' => ['never', ['RuntimeException']],
			'rethrow' => ['never', ['LogicException']],
			'any' => ['never', ['Throwable']],
			'mixed' => ['never', ['', 'RuntimeException']],
			'caught' => ['never', ['RuntimeException']],
			'either' => ['never', ['LogicException', 'RuntimeException']],
			'context' => ['never', ['LogicException', 'RuntimeException']],
			// Its first require's LogicException is caught; the second's context keeps LogicException (below).
			'contexts' => ['never', ['LogicException', 'RuntimeException']],
			'returns' => ['1', []],
			'writes' => ['1', []],
			'page' => ['1', []],
			'all' => ['1', []],
		], $ends);

		$context = $store->get(RuleFixtures::ThrowingInclude . '/context.php');
		self::assertNotNull($context);
		$byContext = array_values(array_map(static fn (array $result): array => $result['ends'], $context->contexts));
		sort($byContext);
		// $flag true: the throw on line 4 always runs, the rest is unreachable. PHPStan walks an if whose condition is
		// always false all the same, so $flag false keeps line 4's class: a class too many, never one too few.
		self::assertSame(
			[['LogicException'], ['LogicException', 'RuntimeException'], ['LogicException', 'RuntimeException']],
			$byContext,
		);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return Extension::configs();
	}

}
