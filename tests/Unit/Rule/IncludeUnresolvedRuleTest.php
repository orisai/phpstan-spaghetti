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
final class IncludeUnresolvedRuleTest extends RuleTestCase
{

	private const Fixtures = __DIR__ . '/Fixtures/Unresolved';

	protected function getRule(): Rule
	{
		return self::getContainer()->getByType(IncludeHeaderRule::class);
	}

	public function testAfterAnIncludeThePackageCannotFollowNothingIsCertainlyUndefined(): void
	{
		$files = [];
		foreach (['page', 'page_plain', 'page_missing', 'page_part', 'part', 'row', 'header'] as $name) {
			$files[] = self::Fixtures . '/' . $name . '.php';
		}

		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$fixtures = self::relative(self::Fixtures);
		$row = $fixtures . '/row.php';
		$read = 'It is read in ' . $row . ' on line 2.';
		$declared = 'The header of the included file declares it on line 2.';
		$this->analyse($files, [
			['Included file ' . $row . ' reads $item, which might not be defined here.', 3, $read],
			['Variable $count of included file ' . $fixtures . '/header.php might not be defined.', 4, $declared],
			['Included file ' . $row . ' reads $item, which is not defined here.', 2, $read],
			['Variable $count of included file ' . $fixtures . '/header.php is not defined.', 3, $declared],
			['Included file ' . $row . ' reads $item, which might not be defined here.', 3, $read],
			['Included file ' . $row . ' reads $item, which might not be defined here.', 3, $read],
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
