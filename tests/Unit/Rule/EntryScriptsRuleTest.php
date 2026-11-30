<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Rule;

use OriPhpstan\Spaghetti\Summary\SummaryStore;
use PHPStan\Rules\Rule;
use PHPStan\Rules\Variables\DefinedVariableRule;
use PHPStan\Testing\RuleTestCase;
use Tests\OriPhpstan\Spaghetti\Extension;
use function file_put_contents;
use function sha1;
use function sys_get_temp_dir;

/**
 * @extends RuleTestCase<DefinedVariableRule>
 */
final class EntryScriptsRuleTest extends RuleTestCase
{

	private const Fixtures = __DIR__ . '/Fixtures/EntryScripts';

	protected function getRule(): Rule
	{
		return self::getContainer()->getByType(DefinedVariableRule::class);
	}

	public function testAConfiguredEntryScriptIsAnalysedWithNoVariablesThoughSomethingIncludesIt(): void
	{
		$files = [self::Fixtures . '/page.php', self::Fixtures . '/both.php'];
		$store = self::getContainer()->getByType(SummaryStore::class);
		$store->build($files);
		$summary = $store->get(self::Fixtures . '/both.php');
		self::assertNotNull($summary);
		self::assertFalse($summary->included);
		$this->analyse($files, [
			['Variable $item might not be defined.', 2],
		]);
	}

	public static function getAdditionalConfigFiles(): array
	{
		// The test container's working directory is PHPStan's phar: the configured path is absolute.
		$config = sys_get_temp_dir() . '/orisai-spaghetti-entry-scripts-' . sha1(__DIR__) . '.neon';
		file_put_contents(
			$config,
			"parameters:\n\torisai:\n\t\tspaghetti:\n\t\t\tentryScripts:\n\t\t\t\t- " . self::Fixtures . "/both.php\n",
		);

		return Extension::configs($config);
	}

}
