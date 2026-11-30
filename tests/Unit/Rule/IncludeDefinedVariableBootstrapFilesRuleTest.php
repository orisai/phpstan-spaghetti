<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Rule;

use OriPhpstan\Spaghetti\Rule\IncludeDefinedVariableRule;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\OriPhpstan\Spaghetti\Extension;
use function file_put_contents;
use function getmypid;
use function is_file;
use function rename;
use function sha1;
use function sys_get_temp_dir;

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
		$tip = RuleFixtures::DefinedTip;
		$files = RuleFixtures::definedFiles();
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$this->analyse($files, [
			[RuleFixtures::definedMessage('db', 'bootstrap.php'), 2, $tip],
			[RuleFixtures::definedMessage('result', 'part.php'), 6, $tip],
			[RuleFixtures::definedMessage('maybe', 'part.php'), 6, $tip],
			[RuleFixtures::definedMessage('db', 'bootstrap.php'), 3, $tip],
			[RuleFixtures::definedMessage('db', 'bootstrap.php'), 3, $tip],
			[RuleFixtures::definedMessage('result', 'part.php'), 8, $tip],
		]);
	}

	public static function getAdditionalConfigFiles(): array
	{
		// Outside var/, which the gates empty between runs: named by its content, written whole, never removed.
		$contents = "parameters:\n\torisai:\n\t\tspaghetti:\n\t\t\tbootstrapFiles:\n\t\t\t\t- "
			. RuleFixtures::Defined . "/counter.php\n";
		$configuration = sys_get_temp_dir() . '/orisai-spaghetti-bootstrap-files-' . sha1($contents) . '.neon';
		if (!is_file($configuration)) {
			$temporary = $configuration . '.' . getmypid();
			file_put_contents($temporary, $contents);
			rename($temporary, $configuration);
		}

		return Extension::configs($configuration);
	}

}
