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
		$tip = 'The header of the included file declares it.';
		$this->analyse($files, [
			['Variable $count of included file ' . $header . ' expects int, string given.', 6, $tip],
			['Variable $missing of included file ' . $header . ' is not defined.', 6, $tip],
			['Variable $count of included file ' . $header . ' expects int, string given.', 7, $tip],
			['Variable $missing of included file ' . $header . ' is not defined.', 7, $tip],
			['Variable $maybe of included file ' . $header . ' might not be defined.', 10, $tip],
			['Variable $title of included file ' . $header . ' expects string, string|null given.', 10, $tip],
		]);
	}

	public function testTheHeaderOfEachTargetOfAConditionalIncludeIsCheckedAtTheSite(): void
	{
		$fixtures = __DIR__ . '/Fixtures/HeaderConditional';
		$files = [$fixtures . '/page.php', $fixtures . '/int_header.php', $fixtures . '/string_header.php'];
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$header = self::relative($fixtures) . '/string_header.php';
		$tip = 'The header of the included file declares it.';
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
		// `$a[$b] = 1;` assigns $a, not $b: the doc naming $b is the header, not PHPStan's inline @var of the statement.
		$this->analyse($files, [
			[
				'Variable $b of included file ' . self::relative($fixtures) . '/inc.php expects int, string given.',
				4,
				'The header of the included file declares it.',
			],
		]);
	}

	public function testTheHeaderIsTheFirstDocNamingAVariableTheFirstStatementDoesNotWrite(): void
	{
		$fixtures = __DIR__ . '/Fixtures/HeaderByContent';
		$names = [
			'after_declare',
			'after_use',
			'after_html',
			'after_comment',
			'before_text',
			'own_assignment',
			'own_foreach',
			'own_static',
			'own_global',
			'later',
			'output',
			'on_namespace',
			'empty_namespace',
			'multi_line',
		];
		$files = [$fixtures . '/page.php'];
		foreach ($names as $name) {
			$files[] = $fixtures . '/' . $name . '.php';
		}

		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$errors = [];
		foreach (['after_declare', 'after_use', 'after_html', 'after_comment', 'before_text'] as $i => $name) {
			$errors[] = [
				'Variable $x of included file ' . self::relative(
					$fixtures,
				) . '/' . $name . '.php expects int, string given.',
				4 + $i,
				'The header of the included file declares it.',
			];
		}

		$errors[] = [
			'Variable $x of included file ' . self::relative(
				$fixtures,
			) . '/on_namespace.php expects int, string given.',
			15,
			'The header of the included file declares it.',
		];
		$errors[] = [
			'Variable $x of included file ' . self::relative(
				$fixtures,
			) . '/multi_line.php expects array{a: int}, \'text\' given.',
			17,
			'The header of the included file declares it.',
		];
		$this->analyse($files, $errors);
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
				'The header of the included file declares it.',
			],
		]);
	}

	public function testAVariableAnEarlierIncludeDefinedIsCheckedAtALaterIncludeTheIncluderNeverNamingIt(): void
	{
		$fixtures = __DIR__ . '/Fixtures/Later';
		$files = [$fixtures . '/main.php', $fixtures . '/a.php', $fixtures . '/b.php', $fixtures . '/none.php'];
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$header = self::relative($fixtures) . '/b.php';
		$tip = 'The header of the included file declares it.';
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
		$tip = 'The header of the included file declares it.';
		$this->analyse($files, [
			[
				'Variable $viaPart of included file ' . $fixtures . '/header.php expects int, string given.',
				7,
				$tip,
			],
			[
				'Variable $hidden of included file ' . $fixtures . '/header.php expects int, string given.',
				7,
				$tip,
			],
			[
				'Variable $written of included file ' . $fixtures . '/header.php expects int, string given.',
				7,
				$tip,
			],
			[
				'Variable $global of included file ' . $fixtures . '/header.php expects int, string given.',
				7,
				$tip,
			],
			[
				'Variable $unset of included file ' . $fixtures . '/header.php expects int, string given.',
				7,
				$tip,
			],
			['Variable $absent of included file ' . $fixtures . '/header.php is not defined.', 7, $tip],
			[
				'Variable $hidden of included file ' . $fixtures . '/by_name.php expects int, string given.',
				8,
				$tip,
			],
			// load() includes it in its own scope, which has no $hidden.
			[
				'Included file ' . $fixtures . '/hidden.php reads $hidden, which is not defined here.',
				17,
				'It is read in ' . $fixtures . '/hidden.php.',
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
