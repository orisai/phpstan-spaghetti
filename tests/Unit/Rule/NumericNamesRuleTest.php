<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Rule;

use OriPhpstan\Spaghetti\Rule\IncludeHeaderRule;
use OriPhpstan\Spaghetti\Seam\Effects\FileVariables;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use PhpParser\ParserFactory;
use PHPStan\Analyser\Error;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\OriPhpstan\Spaghetti\Extension;
use function array_map;

/**
 * @extends RuleTestCase<IncludeHeaderRule>
 */
final class NumericNamesRuleTest extends RuleTestCase
{

	private const Fixtures = __DIR__ . '/Fixtures/NumericNames';

	protected function getRule(): Rule
	{
		return self::getContainer()->getByType(IncludeHeaderRule::class);
	}

	/**
	 * @dataProvider provideUses
	 */
	public function testAVariableOfANumericNameBesideAnIncludeIsAName(string $use): void
	{
		$nodes = (new ParserFactory())->createForNewestSupportedVersion()->parse(
			'<?php ' . $use . "\ninclude 'a.php';\necho \$x;",
		);
		self::assertNotNull($nodes);
		self::assertCount(1, FileVariables::of($nodes)->read()->includeOrigins);
	}

	/**
	 * @return iterable<string, array{string}>
	 */
	public static function provideUses(): iterable
	{
		yield 'compact()' => ["compact('1');"];
		yield 'compact() of an array' => ["compact(['1', ['2']]);"];
		yield 'compact() by call_user_func()' => ["call_user_func('compact', '1');"];
		yield 'compact() by call_user_func_array()' => ["call_user_func_array('compact', ['1']);"];
		yield 'compact() in an arrow function' => ["fn () => compact('1');"];
		yield 'a key of $GLOBALS read' => ["echo \$GLOBALS['1'];"];
		yield 'a key of $GLOBALS written' => ["\$GLOBALS['1'] = 1;"];
		yield 'an integer key of $GLOBALS' => ['$GLOBALS[1] = 1;'];
		yield 'a variable variable' => ["\${'1'} = \${'2'};"];
		yield 'extract()' => ["extract(['1' => 1]);"];
	}

	public function testTheFilesOfAProjectUsingNumericNamesAreJudged(): void
	{
		$files = array_map(
			static fn (string $name): string => self::Fixtures . '/' . $name . '.php',
			['page', 'part', 'numeric', 'through'],
		);
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$found = array_map(
			static fn (Error $error): string => $error->getLine() . ' ' . $error->getIdentifier(),
			$this->gatherAnalyserErrors([$files[0]]),
		);
		self::assertSame([
			'20 orisai.spaghetti.includedVariableUndefined',
			'22 orisai.spaghetti.includedVariableUndefined',
			'23 orisai.spaghetti.includedVariableUndefined',
			'24 orisai.spaghetti.includedVariableUndefined',
			'25 orisai.spaghetti.includedVariableUndefined',
		], $found);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return Extension::configs();
	}

}
