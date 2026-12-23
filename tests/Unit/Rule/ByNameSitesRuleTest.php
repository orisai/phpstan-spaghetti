<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Rule;

use OriPhpstan\Spaghetti\Rule\IncludeHeaderRule;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\OriPhpstan\Spaghetti\Extension;
use function array_map;
use function glob;
use function in_array;
use function sprintf;
use function strlen;
use function strpos;
use function substr;

/**
 * @extends RuleTestCase<IncludeHeaderRule>
 */
final class ByNameSitesRuleTest extends RuleTestCase
{

	private const Fixtures = __DIR__ . '/Fixtures/ByNameSites';

	private const Not = 'is not defined';

	private const MightNot = 'might not be defined';

	protected function getRule(): Rule
	{
		return self::getContainer()->getByType(IncludeHeaderRule::class);
	}

	/**
	 * @param list<array{int, string, string}> $expected the site's line, the included file, the tier
	 *
	 * @dataProvider provideSites
	 */
	public function testASiteIsCertainOnlyWhereNoWriteByNameMayHaveDefinedTheVariable(
		string $page,
		array $expected
	): void
	{
		$files = glob(self::Fixtures . '/*.php');
		self::assertIsArray($files);
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$this->analyse(
			[self::Fixtures . '/' . $page . '.php'],
			array_map(static fn (array $site): array => self::finding(...$site), $expected),
		);
	}

	/**
	 * @return iterable<string, array{string, list<array{int, string, string}>}>
	 */
	public static function provideSites(): iterable
	{
		yield 'a file writing the variable by a known name, another one, any' => ['page_own', [
			[2, 'own_other', self::Not],
			[3, 'own_any', self::MightNot],
		]];

		yield 'the condition of a switch' => ['page_switch', [
			[2, 'needs', self::Not],
			[5, 'needs', self::MightNot],
		]];

		yield 'arguments of methods, by value and by reference' => ['page_arguments', [
			[9, 'needs', self::Not],
			[11, 'needs', self::MightNot],
			[17, 'needs', self::MightNot],
			[26, 'needs', self::MightNot],
		]];

		yield 'extract(), before and after it, and through a file that includes the reading one' => ['page_any', [
			[2, 'needs', self::Not],
			[3, 'declares', self::Not],
			[5, 'needs', self::MightNot],
			[6, 'declares', self::MightNot],
			[7, 'through', self::MightNot],
		]];

		yield 'reads and unset() by name define nothing, a write does on its path' => ['page_variable', [
			[6, 'needs', self::Not],
			[10, 'needs', self::Not],
			[13, 'needs', self::MightNot],
		]];

		yield 'eval' => ['page_eval', [[3, 'needs', self::MightNot]]];

		yield 'an included file writing by name' => ['page_opens', [[3, 'needs', self::MightNot]]];

		yield 'an included file writing known names' => ['page_names', [[3, 'needs', self::Not]]];

		yield 'a write in a condition' => ['page_condition', [
			[3, 'needs', self::MightNot],
			[5, 'needs', self::MightNot],
			[8, 'needs', self::MightNot],
		]];

		yield 'a target of foreach' => ['page_loop', [[3, 'needs', self::MightNot]]];

		yield 'an include the write takes its value from, and one after it in the expression' => ['page_same', [
			[2, 'config', self::Not],
			[3, 'needs', self::MightNot],
		]];

		yield 'a destructuring' => ['page_targets', [[4, 'needs', self::MightNot]]];

		yield 'an argument passed by reference' => ['page_reference', [[4, 'needs', self::MightNot]]];

		yield 'known names of others' => ['page_known', [
			[6, 'needs', self::Not],
			[7, 'declares', self::Not],
		]];

		yield 'known names of the variables' => ['page_defines', []];

		yield 'keys of $GLOBALS' => ['page_globals', [
			[3, 'needs', self::MightNot],
			[4, 'declares', self::Not],
			[6, 'declares', self::MightNot],
		]];

		yield 'functions, closures and methods see their own writes' => ['page_functions', [
			[5, 'needs', self::Not],
			[10, 'needs', self::Not],
			[12, 'needs', self::MightNot],
			[13, 'declares', self::MightNot],
			[19, 'needs', self::Not],
			[26, 'needs', self::Not],
			[30, 'needs', self::MightNot],
			[42, 'needs', self::MightNot],
			[47, 'needs', self::Not],
		]];

		yield 'an arrow function, in a file writing by name' => ['page_arrow', [
			[2, 'needs', self::MightNot],
			[4, 'needs', self::MightNot],
		]];

		yield 'an include in a larger expression that writes by name' => ['page_expression', [
			[6, 'needs', self::MightNot],
		]];

		yield 'an include in a larger expression that defines a variable' => ['page_outcome', [
			[6, 'needs', self::MightNot],
			[7, 'declares', self::Not],
		]];
	}

	/**
	 * @return array{string, int, string}
	 */
	private static function finding(int $line, string $file, string $tier): array
	{
		$included = self::relative(self::Fixtures . '/' . $file . '.php');
		if ($file === 'declares') {
			return [
				sprintf('Variable $declared of included file %s %s.', $included, $tier),
				$line,
				'The header of the included file declares it on line 2.',
			];
		}

		$read = in_array($file, ['through', 'own_other', 'own_any'], true)
			? self::relative(self::Fixtures . '/needs.php')
			: $included;

		return [
			sprintf('Included file %s reads $needed, which %s here.', $included, $tier),
			$line,
			sprintf('It is read in %s on line %d.', $read, 2),
		];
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
