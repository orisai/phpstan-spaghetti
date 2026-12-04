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
			// Foo\compact() and Bar\extract() are user functions, no access to the file's variables (until 2026-11-30
			// judged by the last segment of the name: compact() read $compacted, extract() read everything).
			['Variable $compacted declared by the file header is never read by the file or the files it includes.', 3, $tip],
			['Variable $extracted declared by the file header is never read by the file or the files it includes.', 4, $tip],
			...$parsed,
			// call_user_func() of a scope function's literal name is compiled as a direct call, compact('named') here;
			// of '\extract' it is a dynamic call, which has no access to the variables since PHP 7.1 (until 2026-12-04
			// both read everything).
			['Variable $other declared by the file header is never read by the file or the files it includes.', 4, $tip],
			['Variable $missing declared by the file header is never read by the file or the files it includes.', 4, $tip],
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

	public static function getAdditionalConfigFiles(): array
	{
		return Extension::configs();
	}

}
