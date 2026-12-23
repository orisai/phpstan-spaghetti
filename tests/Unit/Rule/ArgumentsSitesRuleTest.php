<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Rule;

use OriPhpstan\Spaghetti\Rule\IncludeHeaderRule;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\OriPhpstan\Spaghetti\Extension;
use function array_map;
use function glob;
use function sprintf;
use function strlen;
use function strpos;
use function substr;

/**
 * @extends RuleTestCase<IncludeHeaderRule>
 */
final class ArgumentsSitesRuleTest extends RuleTestCase
{

	private const Fixtures = __DIR__ . '/Fixtures/ArgumentsSites';

	protected function getRule(): Rule
	{
		return self::getContainer()->getByType(IncludeHeaderRule::class);
	}

	/**
	 * @param list<array{int, string, string}> $expected the site's line, the included file, what it lacks
	 *
	 * @dataProvider provideSites
	 */
	public function testPhpDefinesTheArgumentsOfTheScriptInTheGlobalScopeOnly(string $page, array $expected): void
	{
		if (self::getContainer()->getParameter('cliArgumentsVariablesRegistered') !== true) {
			self::markTestSkipped('The running PHP does not register $argc and $argv.');
		}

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
		yield 'the global scope, and a function' => ['page', [
			[3, 'declares', 'Variable $argv of included file %s expects string, list<string> given.'],
			[8, 'reads', 'Included file %s reads $argc, which is not defined here.'],
			[8, 'reads', 'Included file %s reads $argv, which is not defined here.'],
			[9, 'declares', 'Variable $argc of included file %s is not defined.'],
			[9, 'declares', 'Variable $argv of included file %s is not defined.'],
			[10, 'shared', 'Included file %s reads $argc, which is not defined here.'],
			[10, 'shared', 'Included file %s reads $argv, which is not defined here.'],
		]];

		yield 'after unset()' => ['page_unsets', [
			[3, 'reads', 'Included file %s reads $argv, which is not defined here.'],
		]];

		yield 'after unset() on some paths' => ['page_unset_maybe', [
			[6, 'reads', 'Included file %s reads $argc, which might not be defined here.'],
		]];

		yield 'a function assigning them' => ['page_assigns', []];

		yield 'a closure' => ['page_closure', [
			[3, 'inner', 'Included file %s reads $argc, which is not defined here.'],
		]];
	}

	/**
	 * @return array{string, int, string}
	 */
	private static function finding(int $line, string $file, string $message): array
	{
		$included = self::relative(self::Fixtures . '/' . $file . '.php');
		if ($file === 'declares') {
			$declared = strpos($message, '$argc') !== false ? 3 : 4;

			return [sprintf($message, $included), $line, sprintf(
				'The header of the included file declares it on line %d.',
				$declared,
			)];
		}

		$read = $file === 'shared' ? self::relative(self::Fixtures . '/reads.php') : $included;

		return [
			sprintf($message, $included),
			$line,
			sprintf('It is read in %s on line %d.', $read, strpos($message, '$argc') !== false ? 2 : 3),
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
