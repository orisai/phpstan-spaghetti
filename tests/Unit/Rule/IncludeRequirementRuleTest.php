<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Rule;

use OriPhpstan\Spaghetti\Rule\IncludeHeaderRule;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\OriPhpstan\Spaghetti\Extension;
use function strlen;
use function strpos;
use function substr;

/**
 * @extends RuleTestCase<IncludeHeaderRule>
 */
final class IncludeRequirementRuleTest extends RuleTestCase
{

	protected function getRule(): Rule
	{
		return self::getContainer()->getByType(IncludeHeaderRule::class);
	}

	public function testAnUnguardedReadOfAnIncludedFileIsReportedAtTheSitesNotDefiningTheVariable(): void
	{
		$files = RuleFixtures::requiresFiles();
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$fixtures = self::relative(RuleFixtures::Requires);
		$row = $fixtures . '/row.php';
		$list = $fixtures . '/list.php';
		$need = $fixtures . '/need.php';
		$self = $fixtures . '/self.php';
		$this->analyse($files, [
			['Included file ' . $list . ' reads $item, which is not defined here.', 2, 'It is read in ' . $row . ' on line 14.'],
			['Included file ' . $need . ' reads $needed, which is not defined here.', 2, 'It is read in ' . $need . ' on line 2.'],
			['Included file ' . $need . ' reads $needed, which might not be defined here.', 6, 'It is read in ' . $need . ' on line 2.'],
			['Included file ' . $self . ' reads $project, which might not be defined here.', 3, 'It is read in ' . $self . ' on line 6.'],
			['Included file ' . $self . ' reads $project, which might not be defined here.', 6, 'It is read in ' . $self . ' on line 6.'],
			['Included file ' . $row . ' reads $item, which might not be defined here.', 7, 'It is read in ' . $row . ' on line 14.'],
			['Included file ' . $row . ' reads $item, which is not defined here.', 3, 'It is read in ' . $row . ' on line 14.'],
			['Included file ' . $row . ' reads $item, which is not defined here.', 5, 'It is read in ' . $row . ' on line 14.'],
		]);
	}

	public function testNoReadAfterAnIncludeThatNeverReturnsIsARequirement(): void
	{
		$dir = RuleFixtures::TerminatingInclude;
		$files = [$dir . '/page_ends.php', $dir . '/ends.php', $dir . '/die.php'];
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$ends = self::relative($dir) . '/ends.php';
		// $after on line 9 runs after require die.php on line 7: no requirement.
		$this->analyse($files, [
			['Included file ' . $ends . ' reads $before, which is not defined here.', 3, 'It is read in ' . $ends . ' on line 5.'],
		]);
	}

	public function testAReadOnlyTheFileItselfLeavesUndefinedIsNoRequirement(): void
	{
		$dir = __DIR__ . '/Fixtures/RequiresOwn';
		$files = [];
		foreach (
			[
				'page',
				'unset',
				'unsetMaybe',
				'assignedMaybe',
				'argued',
				'arguedThrough',
				'unresolved',
				'extracted',
				'offset',
				'property',
			] as $name
		) {
			$files[] = $dir . '/' . $name . '.php';
		}

		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$relative = self::relative($dir);
		// unset.php reads $cleared only after its own unset().
		$this->analyse($files, [
			[
				'Included file ' . $relative . '/unsetMaybe.php reads $title, which is not defined here.',
				3,
				'It is read in ' . $relative . '/unsetMaybe.php on line 2.',
			],
			[
				'Included file ' . $relative . '/assignedMaybe.php reads $name, which is not defined here.',
				4,
				'It is read in ' . $relative . '/assignedMaybe.php on line 2.',
			],
			[
				'Included file ' . $relative . '/argued.php reads $passed, which might not be defined here.',
				9,
				'It is read in ' . $relative . '/argued.php on line 4.',
			],
			[
				'Included file ' . $relative . '/arguedThrough.php reads $codes, which might not be defined here.',
				16,
				'It is read in ' . $relative . '/arguedThrough.php on line 5.',
			],
			[
				'Included file ' . $relative . '/unresolved.php reads $found, which might not be defined here.',
				17,
				'It is read in ' . $relative . '/unresolved.php on line 3.',
			],
			[
				'Included file ' . $relative . '/extracted.php reads $extracted, which might not be defined here.',
				18,
				'It is read in ' . $relative . '/extracted.php on line 3.',
			],
			[
				'Included file ' . $relative . '/offset.php reads $settings, which might not be defined here.',
				19,
				'It is read in ' . $relative . '/offset.php on line 6.',
			],
			[
				'Included file ' . $relative . '/property.php reads $object, which might not be defined here.',
				20,
				'It is read in ' . $relative . '/property.php on line 3.',
			],
		]);
	}

	public function testAReadTheFileDefinesOnSomePathsOnlyIsReportedAtTheSitesNotAlwaysPassingTheVariable(): void
	{
		$files = RuleFixtures::requiresPartlyFiles();
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$fixtures = self::relative(RuleFixtures::RequiresPartly);
		$read = static fn (string $name, int $line, string $target, int $site, string $in, string $how = 'might not be'): array => [
			'Included file ' . $fixtures . '/' . $target . '.php reads $' . $name . ', which ' . $how . ' defined here.',
			$site,
			'It is read in ' . $fixtures . '/' . $in . '.php on line ' . $line . '.',
		];
		$declared = static fn (int $site, string $how): array => [
			'Variable $declared of included file ' . $fixtures . '/partly.php ' . $how . ' defined.',
			$site,
			'The header of the included file declares it on line 2.',
		];
		// partly.php assigns $always on every path before reading it; through.php passes on what it does not certainly
		// define, reported at the page including it.
		$expected = [
			$declared(2, 'is not'),
			$declared(6, 'might not be'),
			$declared(6, 'is not'),
			$read('property', 4, 'weak', 2, 'weak', 'is not'),
			$read('passed', 6, 'weak', 2, 'weak', 'is not'),
			$read('found', 9, 'weak', 2, 'weak'),
			$read('extracted', 11, 'weak', 2, 'weak'),
			// extract() or $$name before the read may define the variable.
			$read('byName', 3, 'named', 2, 'named'),
			$read('byVariable', 6, 'named', 2, 'named'),
		];
		foreach (['assigned' => 12, 'offset' => 13, 'written' => 14, 'included' => 15] as $name => $line) {
			$expected[] = $read($name, $line, 'partly', 2, 'partly');
			$expected[] = $read($name, $line, 'partly', 6, 'partly');
			$expected[] = $read($name, $line, 'through', 2, 'partly');
		}

		$this->analyse($files, $expected);
	}

	private static function relative(string $path): string
	{
		$workingDirectory = self::getContainer()->getParameter('currentWorkingDirectory');
		self::assertIsString($workingDirectory);

		return strpos($path, $workingDirectory . '/') === 0
			? substr($path, strlen($workingDirectory) + 1)
			: $path;
	}

	public function testAReadInACatchAroundAnIncludeThatNeverReturnsIsARequirementWhateverItsClass(): void
	{
		// runtime.php throws RuntimeException, exits.php exits: PHPStan walks both catches all the same.
		$dir = RuleFixtures::ThrowingInclude;
		$files = [];
		foreach (['page', 'writes', 'runtime', 'logic', 'exits', 'transitive'] as $name) {
			$files[] = $dir . '/' . $name . '.php';
		}

		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$writes = self::relative($dir) . '/writes.php';
		$this->analyse($files, [
			['Included file ' . $writes . ' reads $needExited, which is not defined here.', 3, 'It is read in ' . $writes . ' on line 46.'],
			['Included file ' . $writes . ' reads $needOther, which is not defined here.', 3, 'It is read in ' . $writes . ' on line 30.'],
		]);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return Extension::configs();
	}

}
