<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Rule;

use OriPhpstan\Spaghetti\Rule\HeaderVariableUnusedRule;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\OriPhpstan\Spaghetti\Extension;
use function basename;
use function dirname;
use function glob;
use function in_array;

/**
 * @extends RuleTestCase<HeaderVariableUnusedRule>
 */
final class HeaderVariableUnusedRuleTest extends RuleTestCase
{

	private const Fixtures = __DIR__ . '/Fixtures/HeaderReads';

	private const Fix = 'tests/Integration/Fixtures/HeaderFix';

	private const Files = ['page', 'header', 'part', 'hidden', 'by_name', 'qualified', 'parsed', 'called', 'dynamic'];

	private const Tip = 'The tag can be removed; while it declares the variable, every include site still has to pass it.';

	protected function getRule(): Rule
	{
		return self::getContainer()->getByType(HeaderVariableUnusedRule::class);
	}

	public function testAHeaderVariableNeitherTheFileNorWhatItIncludesReadsIsReported(): void
	{
		$files = [];
		foreach (self::Files as $name) {
			$files[] = self::Fixtures . '/' . $name . '.php';
		}

		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$tip = self::Tip;
		$this->analyse($files, [
			['Variable $hidden declared by the file header is never read by the file or the files it includes.', 4, $tip],
			['Variable $written declared by the file header is never read by the file or the files it includes.', 5, $tip],
			['Variable $unset declared by the file header is never read by the file or the files it includes.', 7, $tip],
			['Variable $absent declared by the file header is never read by the file or the files it includes.', 8, $tip],
			// Foo\compact() and Bar\extract() are user functions, no access to the file's variables.
			['Variable $compacted declared by the file header is never read by the file or the files it includes.', 3, $tip],
			['Variable $extracted declared by the file header is never read by the file or the files it includes.', 4, $tip],
			// parse_str() of one argument, an error since PHP 8.0, only writes a variable that holds no array.
			['Variable $unread declared by the file header is never read by the file or the files it includes.', 4, $tip],
			// call_user_func() of a scope function's literal name is compiled as a direct call, compact('named') here;
			// of '\extract' it is a dynamic call, which has no access to the variables since PHP 7.1.
			['Variable $other declared by the file header is never read by the file or the files it includes.', 4, $tip],
			['Variable $missing declared by the file header is never read by the file or the files it includes.', 4, $tip],
		]);
	}

	public function testAVariableTheFileAssignsOnEveryPathBeforeReadingItIsNotRead(): void
	{
		$files = [];
		foreach (['page', 'assigned', 'before', 'after'] as $name) {
			$files[] = __DIR__ . '/Fixtures/AssignedFirst/' . $name . '.php';
		}

		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$this->analyse($files, [
			['Variable $overwritten declared by the file header is never read by the file or the files it includes.', 3, self::Tip],
			['Variable $afterInclude declared by the file header is never read by the file or the files it includes.', 8, self::Tip],
			['Variable $guarded declared by the file header is never read by the file or the files it includes.', 11, self::Tip],
		]);
	}

	public function testAHeaderFollowedByTheFirstAssignmentsOwnDocIsTheHeader(): void
	{
		$files = [__DIR__ . '/Fixtures/HeaderTwoDocs/page.php', __DIR__ . '/Fixtures/HeaderTwoDocs/part.php'];
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$this->analyse($files, [
			['Variable $unread declared by the file header is never read by the file or the files it includes.', 3, self::Tip],
		]);
	}

	public function testAReadTwoIncludesDeepCountsOnlyThroughTopLevelIncludes(): void
	{
		$files = [];
		foreach (['page', 'a', 'b', 'c', 'd'] as $name) {
			$files[] = __DIR__ . '/Fixtures/HeaderChain/' . $name . '.php';
		}

		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$this->analyse($files, [
			['Variable $y declared by the file header is never read by the file or the files it includes.', 4, self::Tip],
		]);
	}

	public function testAnIncludeInAFunctionThatCannotBeResolvedMakesTheReadNotJudged(): void
	{
		$fixtures = __DIR__ . '/Fixtures/HeaderReadsOpaque';
		$files = [];
		foreach (['page', 'header', 'closure', 'outer', 'functions', 'second', 'known', 'reads', 'local', 'localPart'] as $name) {
			$files[] = $fixtures . '/' . $name . '.php';
		}

		self::getContainer()->getByType(SummaryStore::class)->build($files);
		// A file run in a function sees the variables through global and $GLOBALS only; local.php runs in a function
		// itself, so its header variable and that of localPart.php, which it includes, are no globals.
		$this->analyse($files, [
			self::byInclude('unread', $fixtures . '/header.php', 9, 4, ' through global'),
			self::byInclude('unread', $fixtures . '/closure.php', 4, 2, ' through global'),
			self::byInclude('nested', $fixtures . '/second.php', 2, 2, ' through global'),
			['Variable $unread declared by the file header is never read by the file or the files it includes.', 6, self::Tip],
			['Variable $local declared by the file header is never read by the file or the files it includes.', 2, self::Tip],
			['Variable $local declared by the file header is never read by the file or the files it includes.', 2, self::Tip],
		]);
	}

	public function testAnIncludeAtTheTopLevelOrAReadByNameMakesTheReadNotJudged(): void
	{
		$fixtures = __DIR__ . '/Fixtures/HeaderReadsByName';
		$files = [];
		foreach (
			[
				'page',
				'include',
				'outer',
				'middle',
				'inner',
				'outerName',
				'middleName',
				'innerName',
				'variable',
				'compacted',
				'defined',
				'globals',
				'key',
				'evaluated',
				'extracted',
				'declared',
				'loaded',
				'anyGlobals',
				'twice',
				'before',
				'localInclude',
				'localName',
				'localKey',
				'localDeep',
			] as $name
		) {
			$files[] = $fixtures . '/' . $name . '.php';
		}

		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$this->analyse($files, [
			self::byInclude('unread', $fixtures . '/include.php', 9, 4),
			// Assigned on every path before the include, which cannot see the value passed.
			['Variable $assigned declared by the file header is never read by the file or the files it includes.', 5, self::Tip],
			self::byInclude('deep', $fixtures . '/inner.php', 3, 2),
			self::byName('deepName', 'get_defined_vars()', $fixtures . '/innerName.php', 2, 2),
			self::byName('unread', 'a variable variable', $fixtures . '/variable.php', 4, 2),
			self::byName('unread', 'compact()', $fixtures . '/compacted.php', 6, 4),
			self::byName('unread', 'get_defined_vars()', $fixtures . '/defined.php', 3, 2),
			self::byName('unread', '$GLOBALS', $fixtures . '/globals.php', 7, 4),
			['Variable $keyed declared by the file header is never read by the file or the files it includes.', 4, self::Tip],
			self::byName('unread', 'eval', $fixtures . '/evaluated.php', 7, 4),
			['Variable $unread declared by the file header is never read by the file or the files it includes.', 2, self::Tip],
			// The function imports a global it does not read.
			['Variable $viaFunction declared by the file header is never read by the file or the files it includes.', 2, self::Tip],
			self::byName('viaFunction', '$GLOBALS', $fixtures . '/anyGlobals.php', 3, 2),
			// The first cause of the file itself, in source order, before those of the files it includes.
			self::byInclude('twice', $fixtures . '/twice.php', 6, 2, ' through global'),
			['Variable $assigned declared by the file header is never read by the file or the files it includes.', 2, self::Tip],
			// The top level of a file run in a function sees the function's variables.
			self::byInclude('local', $fixtures . '/localInclude.php', 3, 2),
			self::byName('local', 'get_defined_vars()', $fixtures . '/localName.php', 3, 2),
			self::byName('deepLocal', 'get_defined_vars()', $fixtures . '/innerName.php', 2, 2),
			// $GLOBALS has no variable of the function the file runs in.
			['Variable $local declared by the file header is never read by the file or the files it includes.', 2, self::Tip],
		]);
	}

	public function testAnIncludedFileOutsideTheAnalysedPathsMakesTheReadNotJudged(): void
	{
		$fixtures = __DIR__ . '/Fixtures/HeaderReadsOutside';
		$files = glob($fixtures . '/app/*.php');
		self::assertNotFalse($files);
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$app = $fixtures . '/app';
		$code = $fixtures . '/outside/code.php';
		$this->analyse($files, [
			// Assigned on every path before the include, which cannot see the value passed.
			['Variable $assigned declared by the file header is never read by the file or the files it includes.', 2, self::Tip],
			self::byOutside('deep', $app . '/middle.php', 3, $code),
			self::byOutside('direct', $app . '/direct.php', 3, $code),
			// A path of two files, the first of which is analysed and includes another file outside.
			self::byOutside('either', $app . '/either.php', 3, $fixtures . '/outside/contract.php'),
			self::byOutside('global', $app . '/function.php', 5, $code, ' through global'),
			// The file runs in a function itself: its header variable is no global.
			['Variable $local declared by the file header is never read by the file or the files it includes.', 2, self::Tip],
			['Variable $missing declared by the file header is never read by the file or the files it includes.', 2, self::Tip],
			// A file without PHP code reads nothing.
			['Variable $static declared by the file header is never read by the file or the files it includes.', 2, self::Tip],
			self::byOutside('twice', $app . '/twice.php', 3, $fixtures . '/outside/contract.php'),
		]);
	}

	public function testATagOfAMultiLineTypeIsReportedOnItsLine(): void
	{
		$files = self::fixFiles();
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$this->analyse([self::fixtures() . '/src/multi_line.php'], [
			['Variable $multi declared by the file header is never read by the file or the files it includes.', 5, self::Tip],
		]);
	}

	public function testAVariableAFileWithOutputsOnlyWritesMayBeAnOutput(): void
	{
		$files = [self::fixtures() . '/sites/outputs_page.php', self::fixtures() . '/sites/outputs.php'];
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$written = 'The file only writes or unsets the variable. If an including file reads what it writes, declare it with '
			. '@orisai-spaghetti-var-out instead of the tag, otherwise remove the tag.';
		$this->analyse($files, [
			['Variable $read declared by the file header is never read by the file or the files it includes.', 3, $written],
			['Variable $unread declared by the file header is never read by the file or the files it includes.', 4, $written],
			['Variable $gone declared by the file header is never read by the file or the files it includes.', 5, $written],
			['Variable $removable declared by the file header is never read by the file or the files it includes.', 6, self::Tip],
		]);
	}

	/**
	 * @return iterable<array{string}>
	 */
	public static function provideFixes(): iterable
	{
		foreach (self::fixFiles() as $file) {
			// The later rounds of fix() analyse a copy nothing includes: the last tag of a doc comment stays there.
			if (!in_array(basename($file), ['several_only.php', 'header_only.php'], true)) {
				yield basename($file) => [basename($file)];
			}
		}
	}

	/**
	 * @dataProvider provideFixes
	 */
	public function testTheFixRemovesTheTags(string $name): void
	{
		self::getContainer()->getByType(SummaryStore::class)->build(self::fixFiles());

		$this->fix(self::fixtures() . '/src/' . $name, self::fixtures() . '/expected/' . $name);
	}

	private static function fixtures(): string
	{
		return dirname(__DIR__, 3) . '/' . self::Fix;
	}

	/**
	 * @return list<string>
	 */
	private static function fixFiles(): array
	{
		$files = glob(self::fixtures() . '/src/*.php');
		self::assertNotFalse($files);

		return $files;
	}

	/**
	 * @return array{string, int, string}
	 */
	private static function byInclude(string $name, string $file, int $at, int $line, string $how = ''): array
	{
		return [
			'Variable $' . $name . ' declared by the file header is not read by the known code, but the include in ' . $file
			. ' on line ' . $at . ' cannot be resolved to a file, which may read it' . $how . '.',
			$line,
			'Whether the variable is used is not judged. Resolve the include path, or remove the tag if nothing included'
			. ' there reads the variable.',
		];
	}

	/**
	 * @return array{string, int, string}
	 */
	private static function byOutside(string $name, string $file, int $at, string $target, string $how = ''): array
	{
		return [
			'Variable $' . $name . ' declared by the file header is not read by the known code, but the include in ' . $file
			. ' on line ' . $at . ' runs ' . $target . ', which is outside the analysed paths and may read it' . $how . '.',
			2,
			'Whether the variable is used is not judged. Add the file to the analysed paths, or remove the tag if nothing'
			. ' included there reads the variable.',
		];
	}

	/**
	 * @return array{string, int, string}
	 */
	private static function byName(string $name, string $what, string $file, int $at, int $line): array
	{
		return [
			'Variable $' . $name . ' declared by the file header is not read by the known code, but ' . $what . ' in ' . $file
			. ' on line ' . $at . ' may use it by name.',
			$line,
			'Whether the variable is used is not judged. Name the variable where it is used, or remove the tag if nothing'
			. ' uses it there.',
		];
	}

	public static function getAdditionalConfigFiles(): array
	{
		return Extension::configs();
	}

}
