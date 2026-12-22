<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Rule;

use OriPhpstan\Spaghetti\Rule\IncludeHeaderRule;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\OriPhpstan\Spaghetti\Extension;
use function array_map;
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
		$expected = ['6 ' . $possibly . RuleFixtures::RequiresDefined . '/needs.php on line 2.'];
		$expected[] = '5 orisai.spaghetti.includedVariableUndefined The header of the included file declares it on line 2.';
		for ($line = 21; $line <= 28; $line++) {
			$expected[] = '2 ' . $possibly . RuleFixtures::RequiresDefined . '/kinds.php on line ' . $line . '.';
		}

		sort($expected);
		self::assertSame($expected, $found);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return Extension::configs(__DIR__ . '/maybeUndefined.neon');
	}

}
