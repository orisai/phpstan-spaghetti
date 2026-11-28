<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Rule;

use OriPhpstan\Spaghetti\Rule\IncludeDefinedVariableRule;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

/**
 * @extends RuleTestCase<IncludeDefinedVariableRule>
 */
final class IncludeDefinedVariableRuleTest extends RuleTestCase
{

	public const Fixtures = __DIR__ . '/Fixtures/Defined';

	public const Tip = 'Assign it in the including file, declare the included file a bootstrap file '
		. '(orisai.spaghetti.bootstrapFiles) or ignore the finding.';

	protected function getRule(): Rule
	{
		return self::getContainer()->getByType(IncludeDefinedVariableRule::class);
	}

	public function testANewVariableReadAfterAnIncludeThatIsNoBootstrapIncludeIsReported(): void
	{
		$files = self::build();
		$this->analyse($files, [
			[self::message('result', 'part.php'), 6, self::Tip],
			[self::message('maybe', 'part.php'), 6, self::Tip],
			[self::message('i', 'counter.php'), 3, self::Tip],
			[self::message('db', 'bootstrap.php'), 3, self::Tip],
			[self::message('i', 'counter.php'), 4, self::Tip],
		]);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return [__DIR__ . '/../../../extension.neon'];
	}

	/**
	 * @return list<string>
	 */
	public static function files(): array
	{
		$files = [];
		foreach (['page', 'bootstrap', 'part', 'configured', 'late', 'counter', 'loop', 'continues', 'counted'] as $name) {
			$files[] = self::Fixtures . '/' . $name . '.php';
		}

		return $files;
	}

	/**
	 * @return list<string>
	 */
	private static function build(): array
	{
		$files = self::files();
		self::getContainer()->getByType(SummaryStore::class)->build($files);

		return $files;
	}

	public static function message(string $name, string $file): string
	{
		return 'Variable $' . $name . ' read after the include is defined only by included file ' . self::Fixtures . '/'
			. $file . '.';
	}

}
