<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Rule;

use OriPhpstan\Spaghetti\Rule\IncludeHeaderRule;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\OriPhpstan\Spaghetti\Extension;
use function sprintf;
use function strlen;
use function strpos;
use function substr;

/**
 * @extends RuleTestCase<IncludeHeaderRule>
 */
final class IncludeHeaderRuleTest extends RuleTestCase
{

	private const Fixtures = __DIR__ . '/Fixtures/Header';

	protected function getRule(): Rule
	{
		return self::getContainer()->getByType(IncludeHeaderRule::class);
	}

	public function testAnIncludeSitePassingAVariableTheHeaderDoesNotAcceptOrNotDefiningItIsReported(): void
	{
		$files = [self::Fixtures . '/page.php', self::Fixtures . '/other_page.php', self::Fixtures . '/header.php'];
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$fixtures = self::relative(self::Fixtures);

		$header = $fixtures . '/header.php';
		$tip = 'The header of the included file declares it on line %d.';
		$this->analyse($files, [
			['Variable $count of included file ' . $header . ' expects int, string given.', 6, sprintf($tip, 3)],
			['Variable $missing of included file ' . $header . ' is not defined.', 6, sprintf($tip, 7)],
			['Variable $count of included file ' . $header . ' expects int, string given.', 7, sprintf($tip, 3)],
			['Variable $missing of included file ' . $header . ' is not defined.', 7, sprintf($tip, 7)],
			['Variable $maybe of included file ' . $header . ' might not be defined.', 10, sprintf($tip, 6)],
			['Variable $title of included file ' . $header . ' expects string, string|null given.', 10, sprintf(
				$tip,
				4,
			)],
		]);
	}

	public function testTheHeaderOfEachTargetOfAConditionalIncludeIsCheckedAtTheSite(): void
	{
		$fixtures = __DIR__ . '/Fixtures/HeaderConditional';
		$files = [$fixtures . '/page.php', $fixtures . '/int_header.php', $fixtures . '/string_header.php'];
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$header = self::relative($fixtures) . '/string_header.php';
		$tip = 'The header of the included file declares it on line 2.';
		$this->analyse($files, [
			['Variable $count of included file ' . $header . ' expects string, int given.', 4, $tip],
			['Variable $count of included file ' . $header . ' expects string, int given.', 6, $tip],
		]);
	}

	public function testADocOnAFirstStatementWritingThroughAnOffsetIsTheHeaderOfTheVariableItReads(): void
	{
		$fixtures = __DIR__ . '/Fixtures/HeaderOnOffset';
		$files = [$fixtures . '/page.php', $fixtures . '/inc.php'];
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		// `$a[$b] = 1;` assigns $a, not $b: the doc naming $b is the header (until 2026-12-04 it stayed on the statement
		// as PHPStan's inline @var, "PHPDoc tag @var with type int is not subtype of type 'x'." in inc.php).
		$this->analyse($files, [
			[
				'Variable $b of included file ' . self::relative($fixtures) . '/inc.php expects int, string given.',
				4,
				'The header of the included file declares it on line 2.',
			],
		]);
	}

	public function testTheHeaderOfAFileOutsideTheAnalysedPathsIsCheckedAtTheIncludeSite(): void
	{
		$fixtures = __DIR__ . '/Fixtures/NotAnalysed';
		$files = [$fixtures . '/app/page.php', $fixtures . '/app/part.php'];
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$this->analyse($files, [
			[
				'Variable $count of included file ' . self::relative(
					$fixtures,
				) . '/outside/contract.php expects int, string given.',
				8,
				'The header of the included file declares it on line 3.',
			],
		]);
	}

	public function testAVariableAnEarlierIncludeDefinedIsCheckedAtALaterIncludeTheIncluderNeverNamingIt(): void
	{
		$fixtures = __DIR__ . '/Fixtures/Later';
		$files = [$fixtures . '/main.php', $fixtures . '/a.php', $fixtures . '/b.php', $fixtures . '/none.php'];
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$header = self::relative($fixtures) . '/b.php';
		$tip = 'The header of the included file declares it on line 2.';
		$this->analyse($files, [
			['Variable $x of included file ' . $header . ' expects string, int given.', 3, $tip],
			['Variable $x of included file ' . $header . ' is not defined.', 2, $tip],
		]);
	}

	public function testEveryHeaderVariableIsCheckedWhetherTheFileReadsItOrNot(): void
	{
		$files = [];
		foreach (['page', 'header', 'part', 'hidden', 'by_name'] as $name) {
			$files[] = self::Fixtures . 'Reads/' . $name . '.php';
		}

		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$fixtures = self::relative(self::Fixtures . 'Reads');
		$tip = 'The header of the included file declares it on line %d.';
		$this->analyse($files, [
			[
				'Variable $viaPart of included file ' . $fixtures . '/header.php expects int, string given.',
				7,
				sprintf($tip, 3),
			],
			[
				'Variable $hidden of included file ' . $fixtures . '/header.php expects int, string given.',
				7,
				sprintf($tip, 4),
			],
			[
				'Variable $written of included file ' . $fixtures . '/header.php expects int, string given.',
				7,
				sprintf($tip, 5),
			],
			[
				'Variable $global of included file ' . $fixtures . '/header.php expects int, string given.',
				7,
				sprintf($tip, 6),
			],
			[
				'Variable $unset of included file ' . $fixtures . '/header.php expects int, string given.',
				7,
				sprintf($tip, 7),
			],
			['Variable $absent of included file ' . $fixtures . '/header.php is not defined.', 7, sprintf($tip, 8)],
			[
				'Variable $hidden of included file ' . $fixtures . '/by_name.php expects int, string given.',
				8,
				sprintf($tip, 2),
			],
			// load() includes it in its own scope, which has no $hidden.
			[
				'Included file ' . $fixtures . '/hidden.php reads $hidden, which is not defined here.',
				17,
				'It is read in ' . $fixtures . '/hidden.php on line 2.',
			],
		]);
	}

	private static function relative(string $path): string
	{
		$workingDirectory = self::getContainer()->getParameter('currentWorkingDirectory');
		self::assertIsString($workingDirectory);

		return strpos($path, $workingDirectory . '/') === 0
			? substr($path, strlen($workingDirectory) + 1)
			: $path;
	}

	public static function getAdditionalConfigFiles(): array
	{
		return Extension::configs();
	}

}
