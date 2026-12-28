<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Rule;

use OriPhpstan\Spaghetti\Rule\IncludeHeaderRule;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\OriPhpstan\Spaghetti\Extension;
use function array_fill;
use function array_map;
use function array_push;
use function sort;

/**
 * Without checkMaybeUndefinedVariables (level 0) PHPStan reports no read of a variable that might not be defined.
 *
 * @extends RuleTestCase<IncludeHeaderRule>
 */
final class IncludeRequirementNotReportedInFileTest extends RuleTestCase
{

	protected function getRule(): Rule
	{
		return self::getContainer()->getByType(IncludeHeaderRule::class);
	}

	public function testAVariableTheIncludedFileDefinesOnSomePathsIsReportedAtTheSite(): void
	{
		$files = [];
		foreach (['page', 'kinds', 'page_defines', 'defines', 'needs'] as $name) {
			$files[] = RuleFixtures::RequiresDefined . '/' . $name . '.php';
		}

		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$found = array_map(
			static fn ($error): string => $error->getLine() . ' ' . $error->getIdentifier() . ' ' . $error->getTip(),
			$this->gatherAnalyserErrors($files),
		);
		sort($found);

		$possibly = 'orisai.spaghetti.includedVariablePossiblyUndefined It is read in ';
		$expected = [
			// The files not given are followed all the same.
			...array_fill(0, 3, '3 ' . $possibly . RuleFixtures::RequiresDefined . '/includes.php.'),
			'3 orisai.spaghetti.includedVariableUndefined It is read in ' . RuleFixtures::RequiresDefined . '/includes.php.',
			'4 ' . $possibly . RuleFixtures::RequiresDefined . '/first.php.',
			'5 orisai.spaghetti.includedVariablePossiblyUndefined The header of the included file declares it.',
			'6 ' . $possibly . RuleFixtures::RequiresDefined . '/needs.php.',
			'7 ' . $possibly . RuleFixtures::RequiresDefined . '/jumps.php.',
		];
		array_push($expected, ...array_fill(0, 8, '2 ' . $possibly . RuleFixtures::RequiresDefined . '/kinds.php.'));

		sort($expected);
		self::assertSame($expected, $found);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return Extension::configs(__DIR__ . '/maybeUndefined.neon');
	}

}
