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

	protected function getRule(): Rule
	{
		return self::getContainer()->getByType(IncludeDefinedVariableRule::class);
	}

	public function testANewVariableReadAfterAnIncludeThatIsNoBootstrapIncludeIsReported(): void
	{
		$files = self::build();
		$this->analyse($files, [
			[RuleFixtures::definedMessage('result', 'part.php'), 6, RuleFixtures::DefinedTip],
			[RuleFixtures::definedMessage('maybe', 'part.php'), 6, RuleFixtures::DefinedTip],
			[RuleFixtures::definedMessage('i', 'counter.php'), 3, RuleFixtures::DefinedTip],
			[RuleFixtures::definedMessage('db', 'bootstrap.php'), 3, RuleFixtures::DefinedTip],
			[RuleFixtures::definedMessage('i', 'counter.php'), 4, RuleFixtures::DefinedTip],
		]);
	}

	public function testAFileDeclaringOutputsHasClosedOutputsAtEveryIncludeBootstrapOrNot(): void
	{
		$fixtures = RuleFixtures::Outputs;
		$this->analyse(RuleFixtures::buildOutputs(self::getContainer()->getByType(SummaryStore::class)), [
			[
				'Variable $leaked read after the include is defined by included file ' . $fixtures
				. '/out.php, which does not declare it as an output.',
				3,
				'Declare it with @var-out in the header of the included file, or assign it in the including file.',
			],
			[
				'Variable $opened read after the include is defined only by included file ' . $fixtures . '/open.php.',
				14,
				RuleFixtures::DefinedTip,
			],
		]);
	}

	public function testAFileDeclaringOutputsOverwritingOrUnsettingAVariableOfTheIncluderIsReported(): void
	{
		$fixtures = __DIR__ . '/Fixtures/Overwrites';
		$files = [];
		foreach (['page', 'loop', 'reset', 'reset_once', 'reset_twice', 'reset_late', 'other'] as $file) {
			$files[] = $fixtures . '/' . $file . '.php';
		}

		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$tip = 'Declare it with @var-out in the header of the included file, or assign it in the including file.';
		$message = static fn (string $name, string $how): string => 'Variable $' . $name . ' read after the include '
			. $how . ' by included file ' . $fixtures . '/loop.php, which does not declare it as an output.';
		$this->analyse($files, [
			[$message('i', 'may be overwritten'), 19, $tip],
			[$message('name', 'is overwritten'), 19, $tip],
			[$message('passed', 'is overwritten'), 19, $tip],
			[$message('gone', 'is unset'), 19, $tip],
			[$message('sometimes', 'may be overwritten'), 19, $tip],
			[$message('matches', 'may be overwritten'), 19, $tip],
			[$message('viaMethod', 'is overwritten'), 19, $tip],
			[$message('viaStatic', 'is overwritten'), 19, $tip],
			[$message('viaNew', 'is overwritten'), 19, $tip],
			[$message('reset', 'is overwritten'), 19, $tip],
			[$message('once', 'is overwritten'), 19, $tip],
			[$message('twice', 'may be overwritten'), 19, $tip],
			[$message('late', 'may be overwritten'), 19, $tip],
		]);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return [__DIR__ . '/../../../extension.neon'];
	}

	/**
	 * @return list<string>
	 */
	private static function build(): array
	{
		$files = RuleFixtures::definedFiles();
		self::getContainer()->getByType(SummaryStore::class)->build($files);

		return $files;
	}

}
