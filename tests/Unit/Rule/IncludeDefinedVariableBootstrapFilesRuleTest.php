<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Rule;

use OriPhpstan\Spaghetti\Rule\IncludeDefinedVariableRule;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use function file_put_contents;
use function getmypid;
use function mkdir;

/**
 * @extends RuleTestCase<IncludeDefinedVariableRule>
 */
final class IncludeDefinedVariableBootstrapFilesRuleTest extends RuleTestCase
{

	protected function getRule(): Rule
	{
		return self::getContainer()->getByType(IncludeDefinedVariableRule::class);
	}

	public function testTheConfiguredBootstrapFilesReplaceTheAutomaticCriterion(): void
	{
		$tip = IncludeDefinedVariableRuleTest::Tip;
		$files = IncludeDefinedVariableRuleTest::files();
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$this->analyse($files, [
			[IncludeDefinedVariableRuleTest::message('db', 'bootstrap.php'), 2, $tip],
			[IncludeDefinedVariableRuleTest::message('result', 'part.php'), 6, $tip],
			[IncludeDefinedVariableRuleTest::message('maybe', 'part.php'), 6, $tip],
			[IncludeDefinedVariableRuleTest::message('db', 'bootstrap.php'), 3, $tip],
			[IncludeDefinedVariableRuleTest::message('db', 'bootstrap.php'), 3, $tip],
			[IncludeDefinedVariableRuleTest::message('result', 'part.php'), 8, $tip],
		]);
	}

	public static function getAdditionalConfigFiles(): array
	{
		$directory = __DIR__ . '/../../../var/tests';
		@mkdir($directory, 0777, true);
		$configuration = $directory . '/bootstrap-files-' . getmypid() . '.neon';
		file_put_contents(
			$configuration,
			"parameters:\n\torisai:\n\t\tspaghetti:\n\t\t\tbootstrapFiles:\n\t\t\t\t- "
			. IncludeDefinedVariableRuleTest::Fixtures . "/counter.php\n",
		);

		return [__DIR__ . '/../../../extension.neon', $configuration];
	}

}
