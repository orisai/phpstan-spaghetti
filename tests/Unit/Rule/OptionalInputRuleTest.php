<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Rule;

use OriPhpstan\Spaghetti\Rule\IncludeHeaderRule;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use function strlen;
use function strpos;
use function substr;

/**
 * @extends RuleTestCase<IncludeHeaderRule>
 */
final class OptionalInputRuleTest extends RuleTestCase
{

	protected function getRule(): Rule
	{
		return self::getContainer()->getByType(IncludeHeaderRule::class);
	}

	public function testAnOptionalInputNeedNotBeDefinedButIsCheckedWhereItIs(): void
	{
		$files = RuleFixtures::optionalFiles();
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$init = self::relative(RuleFixtures::Optional) . '/init.php';
		$this->analyse($files, [
			[
				'Variable $requiresLogin of included file ' . $init . ' expects bool, string given.',
				3,
				'The header of the included file declares it on line 3.',
			],
			[
				'Variable $limit of included file ' . $init . ' expects int, mixed given.',
				8,
				'The header of the included file declares it on line 4.',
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
		return [__DIR__ . '/../../../extension.neon'];
	}

}
