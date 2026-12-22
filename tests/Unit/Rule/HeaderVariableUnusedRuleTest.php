<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Rule;

use OriPhpstan\Spaghetti\Rule\HeaderVariableUnusedRule;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\OriPhpstan\Spaghetti\Extension;
use const PHP_VERSION_ID;

/**
 * @extends RuleTestCase<HeaderVariableUnusedRule>
 */
final class HeaderVariableUnusedRuleTest extends RuleTestCase
{

	private const Fixtures = __DIR__ . '/Fixtures/HeaderReads';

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
		// parse_str() of one argument writes the caller's variables below PHP 8.0 (and so reads by name), an error since.
		$parsed = PHP_VERSION_ID >= 80_000
			? [['Variable $unread declared by the file header is never read by the file or the files it includes.', 4, $tip]]
			: [];
		$this->analyse($files, [
			['Variable $hidden declared by the file header is never read by the file or the files it includes.', 4, $tip],
			['Variable $written declared by the file header is never read by the file or the files it includes.', 5, $tip],
			['Variable $unset declared by the file header is never read by the file or the files it includes.', 7, $tip],
			['Variable $absent declared by the file header is never read by the file or the files it includes.', 8, $tip],
			// Foo\compact() and Bar\extract() are user functions, no access to the file's variables.
			['Variable $compacted declared by the file header is never read by the file or the files it includes.', 3, $tip],
			['Variable $extracted declared by the file header is never read by the file or the files it includes.', 4, $tip],
			...$parsed,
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
		$closure = $fixtures . '/closure.php';
		$message = static fn (string $name, string $includes): string => 'Variable $' . $name
			. ' declared by the file header is not read by the known code, but the ' . $includes
			. ' cannot be resolved to a file, which may read it through global.';
		$tip = 'Whether the variable is used is not judged. Resolve the include path, or remove the tag if nothing included'
			. ' there reads the variable.';
		// A file run in a function sees the variables through global and $GLOBALS only; local.php runs in a function
		// itself, so its header variable and that of localPart.php, which it includes, are no globals.
		$this->analyse($files, [
			[$message('unread', 'include in ' . $fixtures . '/header.php on line 9'), 4, $tip],
			[
				$message(
					'unread',
					'includes in ' . $closure . ' on line 4, ' . $closure . ' on line 8, ' . $closure
					. ' on line 9 and 1 more',
				),
				2,
				$tip,
			],
			[$message('nested', 'include in ' . $fixtures . '/second.php on line 2'), 2, $tip],
			['Variable $unread declared by the file header is never read by the file or the files it includes.', 6, self::Tip],
			['Variable $local declared by the file header is never read by the file or the files it includes.', 2, self::Tip],
			['Variable $local declared by the file header is never read by the file or the files it includes.', 2, self::Tip],
		]);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return Extension::configs();
	}

}
