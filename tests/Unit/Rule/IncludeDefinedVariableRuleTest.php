<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Rule;

use OriPhpstan\Spaghetti\Rule\IncludeDefinedVariableRule;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\OriPhpstan\Spaghetti\Extension;
use function sprintf;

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
				'Declare it with @orisai-spaghetti-var-out in the header of the included file, or assign it in the including file.',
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
		require_once __DIR__ . '/Fixtures/Overwrites/functions.php';
		$files = [];
		foreach (['page', 'loop', 'reset', 'reset_once', 'reset_twice', 'reset_late', 'other'] as $file) {
			$files[] = $fixtures . '/' . $file . '.php';
		}

		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$line = 33;
		$tip = 'Declare it with @orisai-spaghetti-var-out in the header of the included file, or assign it in the including file.';
		$message = static fn (string $name, string $how): string => 'Variable $' . $name . ' read after the include '
			. $how . ' by included file ' . $fixtures . '/loop.php, which does not declare it as an output.';
		$this->analyse($files, [
			[$message('i', 'may be overwritten'), $line, $tip],
			[$message('name', 'is overwritten'), $line, $tip],
			[$message('passed', 'is overwritten'), $line, $tip],
			[$message('gone', 'is unset'), $line, $tip],
			[$message('sometimes', 'may be overwritten'), $line, $tip],
			[$message('matches', 'may be overwritten'), $line, $tip],
			[$message('viaMethod', 'may be overwritten'), $line, $tip],
			[$message('viaStatic', 'may be overwritten'), $line, $tip],
			[$message('viaNew', 'may be overwritten'), $line, $tip],
			[$message('viaMethodOut', 'is overwritten'), $line, $tip],
			[$message('viaStaticOut', 'is overwritten'), $line, $tip],
			[$message('viaNewOut', 'is overwritten'), $line, $tip],
			[$message('maybe', 'may be overwritten'), $line, $tip],
			[$message('matched', 'is overwritten'), $line, $tip],
			[$message('matchedDynamic', 'is overwritten'), $line, $tip],
			[$message('parsed', 'is overwritten'), $line, $tip],
			[$message('imageInfo', 'may be overwritten'), $line, $tip],
			[$message('maybeFn', 'may be overwritten'), $line, $tip],
			[$message('filledFn', 'is overwritten'), $line, $tip],
			[$message('bound', 'may be overwritten'), $line, $tip],
			[$message('boundStatic', 'may be overwritten'), $line, $tip],
			[$message('invoked', 'may be overwritten'), $line, $tip],
			[$message('mapped', 'may be overwritten'), $line, $tip],
			[$message('created', 'is defined'), $line, $tip],
			[$message('reset', 'is overwritten'), $line, $tip],
			[$message('once', 'is overwritten'), $line, $tip],
			[$message('twice', 'may be overwritten'), $line, $tip],
			[$message('late', 'may be overwritten'), $line, $tip],
		]);
	}

	public function testAFileWithAHeaderOverwritingOrUnsettingAVariableOfTheIncluderIsReportedWithoutOutputsToo(): void
	{
		$fixtures = __DIR__ . '/Fixtures/OverwritesHeader';
		$files = [];
		foreach (['page', 'part', 'further', 'bootstrap', 'settings', 'no_header', 'plain'] as $file) {
			$files[] = $fixtures . '/' . $file . '.php';
		}

		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$tip = 'Declare it with @orisai-spaghetti-var-out in the header of the included file, or assign it in the including file.';
		$message = static fn (string $name, string $how, string $file): string => 'Variable $' . $name
			. ' read after the include ' . $how . ' by included file ' . $fixtures . '/' . $file
			. '.php, which does not declare it as an output.';
		$this->analyse($files, [
			[$message('name', 'is overwritten', 'part'), 12, $tip],
			[$message('sometimes', 'may be overwritten', 'part'), 12, $tip],
			[$message('gone', 'is unset', 'part'), 12, $tip],
			[$message('further', 'is overwritten', 'part'), 12, $tip],
			[$message('own', 'is overwritten', 'settings'), 5, $tip],
		]);
	}

	public function testInALoopAnIncludeReadsWhatOneLeftOnThePreviousPass(): void
	{
		$fixtures = __DIR__ . '/Fixtures/OverwritesLoop';
		$files = [];
		foreach ([
			'page',
			'alone',
			'once_of_two',
			'initialised',
			'declared',
			'alone_initialised',
			'alone_reset',
			'alone_declared',
			'alone_once',
			'no_loop',
			'leaves',
			'leaves_once',
			'leaves_twice',
			'initialises',
			'declares',
		] as $file) {
			$files[] = $fixtures . '/' . $file . '.php';
		}

		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$tip = 'Declare it with @orisai-spaghetti-var-out in the header of the included file, or assign it in the including file.';
		$message = 'Variable $label read after the include may be overwritten by included file '
			. $fixtures . '/%s.php, which does not declare it as an output.';
		$this->analyse($files, [
			[sprintf($message, 'leaves'), 4, $tip],
			[sprintf($message, 'leaves_once'), 4, $tip],
			[sprintf($message, 'leaves_twice'), 4, $tip],
			[sprintf($message, 'leaves'), 5, $tip],
			[sprintf($message, 'leaves'), 7, $tip],
		]);
	}

	public function testALaterIncludeReadsAVariableWhenItsFirstMentionInPhpsOrderReadsIt(): void
	{
		$fixtures = __DIR__ . '/Fixtures/FirstMention';
		$files = [];
		foreach (['page', 'bootstrap', 'define', 'clean', 'count'] as $name) {
			$files[] = $fixtures . '/' . $name . '.php';
		}

		self::getContainer()->getByType(SummaryStore::class)->build($files);
		// count.php's `$count = $count + 1;` reads $count before it writes it; clean.php's unset($tmp) reads nothing.
		$this->analyse($files, [
			[
				'Variable $count read after the include is defined only by included file ' . $fixtures . '/define.php.',
				4,
				RuleFixtures::DefinedTip,
			],
		]);
	}

	public function testAVariableTheLaterIncludeReadingItDeclaresIsAContract(): void
	{
		$fixtures = __DIR__ . '/Fixtures/DeclaredReads';
		$files = [];
		foreach ([
			'page',
			'bootstrap',
			'define',
			'declares',
			'through',
			'nested',
			'covers',
			'reads',
			'plain',
		] as $name) {
			$files[] = $fixtures . '/' . $name . '.php';
		}

		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$message = static fn (string $name): string => 'Variable $' . $name
			. ' read after the include is defined only by included file ' . $fixtures . '/define.php.';
		// $partly is read by a file declaring it and by one that does not, $includer by the including file too.
		$this->analyse($files, [
			[$message('undeclared'), 4, RuleFixtures::DefinedTip],
			[$message('partly'), 4, RuleFixtures::DefinedTip],
			[$message('includer'), 4, RuleFixtures::DefinedTip],
		]);
	}

	public function testAVariableEveryFileWritingItDeclaresAsAnOutputIsAContract(): void
	{
		$fixtures = __DIR__ . '/Fixtures/DeclaredWrites';
		$files = [];
		foreach (['page', 'bootstrap', 'through', 'makes', 'again', 'covers', 'writes'] as $name) {
			$files[] = $fixtures . '/' . $name . '.php';
		}

		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$message = static fn (string $name): string => 'Variable $' . $name
			. ' read after the include is defined only by included file ' . $fixtures . '/through.php.';
		// writes.php does not declare $covered, covers.php including it does.
		$this->analyse($files, [
			[$message('own'), 4, RuleFixtures::DefinedTip],
			[$message('remade'), 4, RuleFixtures::DefinedTip],
			[$message('twice'), 4, RuleFixtures::DefinedTip],
		]);
	}

	public function testALaterIncludeReadsAVariableWhereTheValueOnEntryMayReachARead(): void
	{
		$fixtures = __DIR__ . '/Fixtures/ReadFirst';
		$files = [];
		foreach (['top', 'page', 'bootstrap', 'define', 'reader', 'inner'] as $name) {
			$files[] = $fixtures . '/' . $name . '.php';
		}

		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$message = static fn (string $name): string => 'Variable $' . $name
			. ' read after the include is defined only by included file ' . $fixtures . '/define.php.';
		$this->analyse($files, [
			[$message('branch'), 4, RuleFixtures::DefinedTip],
			[$message('caught'), 4, RuleFixtures::DefinedTip],
			[$message('looped'), 4, RuleFixtures::DefinedTip],
			[$message('used'), 4, RuleFixtures::DefinedTip],
		]);
	}

	public function testABootstrapIncludeIsTheFirstOnItsPathAfterOnlyAssignmentsItsTargetReads(): void
	{
		$fixtures = __DIR__ . '/Fixtures/BootstrapFlow';
		$files = [];
		foreach (['branch', 'returned', 'extracted', 'assigned', 'later', 'boot', 'other'] as $name) {
			$files[] = $fixtures . '/' . $name . '.php';
		}

		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$message = 'Variable $db read after the include is defined only by included file ' . $fixtures . '/boot.php.';
		// branch.php includes boot.php first on its path, returned.php assigns $early only on a path that returns.
		$this->analyse($files, [
			[$message, 3, RuleFixtures::DefinedTip],
			[$message, 3, RuleFixtures::DefinedTip],
			[$message, 3, RuleFixtures::DefinedTip],
		]);
	}

	public function testWhatAnIncludedFileOnlyReadsIsNotOverwritten(): void
	{
		$fixtures = __DIR__ . '/Fixtures/TargetWrites';
		$files = [$fixtures . '/page.php', $fixtures . '/reads.php'];

		self::getContainer()->getByType(SummaryStore::class)->build($files);
		// An array literal passed to a call is a temporary: count([$rows][0]) only reads $rows; a destructuring target
		// writes $list, not the offset $i it reads nor the $key of the arrow function in it.
		$this->analyse($files, [
			[
				'Variable $list read after the include may be overwritten by included file ' . $fixtures
				. '/reads.php, which does not declare it as an output.',
				6,
				'Declare it with @orisai-spaghetti-var-out in the header of the included file, or assign it in the including file.',
			],
		]);
	}

	public function testAWriteInACatchAroundAnIncludeThatNeverReturnsIsAClosedOutputWhateverItsClass(): void
	{
		// runtime.php throws RuntimeException, exits.php exits: PHPStan walks both catches all the same.
		$dir = RuleFixtures::ThrowingInclude;
		$files = [];
		foreach (['page', 'writes', 'runtime', 'logic', 'exits', 'transitive'] as $name) {
			$files[] = $dir . '/' . $name . '.php';
		}

		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$undeclared = 'Variable $%s read after the include is defined by included file ' . $dir
			. '/writes.php, which does not declare it as an output.';
		$tip = 'Declare it with @orisai-spaghetti-var-out in the header of the included file, or assign it in the including file.';
		$this->analyse($files, [
			[sprintf($undeclared, 'leakedExited'), 3, $tip],
			[sprintf($undeclared, 'leakedOther'), 3, $tip],
		]);
	}

	public function testAReadAfterTheIncludeIsReportedWhenTheIncludedValueMayReachIt(): void
	{
		$fixtures = __DIR__ . '/Fixtures/ValueReads';
		$files = [];
		foreach ([
			'catch',
			'foreach',
			'extract',
			'arrow',
			'use',
			'closure',
			'conditional',
			'returned',
			'rebound',
			'loop',
			'later',
			'part',
			'closed',
			'reader',
		] as $name) {
			$files[] = $fixtures . '/' . $name . '.php';
		}

		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$defined = 'Variable $result read after the include is defined only by included file ' . $fixtures . '/part.php.';
		$this->analyse($files, [
			[$defined, 3, RuleFixtures::DefinedTip],
			[$defined, 3, RuleFixtures::DefinedTip],
			[$defined, 3, RuleFixtures::DefinedTip],
			[$defined, 3, RuleFixtures::DefinedTip],
			[$defined, 3, RuleFixtures::DefinedTip],
			[$defined, 3, RuleFixtures::DefinedTip],
			[
				'Variable $result read after the include is overwritten by included file ' . $fixtures
				. '/closed.php, which does not declare it as an output.',
				6,
				'Declare it with @orisai-spaghetti-var-out in the header of the included file, or assign it in the including file.',
			],
			[$defined, 3, RuleFixtures::DefinedTip],
		]);
	}

	public function testAnArgumentIsAReadUnlessItsCalleeTakesItByReference(): void
	{
		$fixtures = __DIR__ . '/Fixtures/ArgumentReads';
		require_once __DIR__ . '/Fixtures/ArgumentReads/functions.php';
		$files = [];
		foreach ([
			'function',
			'internal',
			'vendor',
			'static',
			'new',
			'named',
			'unpacked',
			'unknown',
			'outparam',
			'byref',
			'functions',
			'part',
		] as $name) {
			$files[] = $fixtures . '/' . $name . '.php';
		}

		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$defined = 'Variable $result read after the include is defined only by included file ' . $fixtures . '/part.php.';
		$this->analyse($files, [
			[$defined, 3, RuleFixtures::DefinedTip],
			[$defined, 3, RuleFixtures::DefinedTip],
			[$defined, 3, RuleFixtures::DefinedTip],
			[$defined, 3, RuleFixtures::DefinedTip],
			[$defined, 3, RuleFixtures::DefinedTip],
			[$defined, 3, RuleFixtures::DefinedTip],
			[$defined, 3, RuleFixtures::DefinedTip],
			[$defined, 3, RuleFixtures::DefinedTip],
			[$defined, 3, RuleFixtures::DefinedTip],
			[$defined, 37, RuleFixtures::DefinedTip],
		]);
	}

	public function testAByReferenceArgumentIsAReadWhereTheCalleeMayReadTheValueItEntersWith(): void
	{
		$fixtures = __DIR__ . '/Fixtures/ReferenceReads';
		require_once __DIR__ . '/Fixtures/ReferenceReads/functions.php';
		$files = [];
		foreach ([
			'out',
			'trim',
			'some',
			'somequiet',
			'pathread',
			'forward',
			'forwardout',
			'cycle',
			'each',
			'append',
			'suffix',
			'chain',
			'staticout',
			'staticread',
			'goto',
			'alias',
			'dynamic',
			'sort',
			'push',
			'end',
			'settype',
			'deepfirst',
			'nearfirst',
			'functions',
			'part',
		] as $name) {
			$files[] = $fixtures . '/' . $name . '.php';
		}

		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$defined = 'Variable $result read after the include is defined only by included file ' . $fixtures . '/part.php.';
		$expected = [];
		for ($i = 0; $i < 12; $i++) {
			$expected[] = [$defined, 3, RuleFixtures::DefinedTip];
		}

		$expected[] = [$defined, 6, RuleFixtures::DefinedTip];
		$expected[] = [$defined, 13, RuleFixtures::DefinedTip];
		$expected[] = [$defined, 144, RuleFixtures::DefinedTip];
		$this->analyse($files, $expected);
	}

	public function testAKnownCalleeOfATopLevelReadsAndWritesTheGlobalItBindsOrReachesThroughGlobals(): void
	{
		$fixtures = __DIR__ . '/Fixtures/GlobalReads';
		require_once __DIR__ . '/Fixtures/GlobalReads/functions.php';
		$files = [];
		foreach ([
			'echo',
			'echoglobals',
			'assignsome',
			'outerecho',
			'nothing',
			'echothenassign',
			'append',
			'late',
			'twice',
			'other',
			'unset',
			'assign',
			'assignglobals',
			'outerassign',
			'cycle',
			'dynamic',
			'method',
			'static',
			'rebound',
			'appendglobals',
			'filled',
			'goto',
			'deep',
			'localthenglobals',
			'constructed',
			'functions',
			'part',
		] as $name) {
			$files[] = $fixtures . '/' . $name . '.php';
		}

		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$defined = 'Variable $result read after the include is defined only by included file ' . $fixtures . '/part.php.';
		$expected = [];
		for ($i = 0; $i < 10; $i++) {
			$expected[] = [$defined, 3, RuleFixtures::DefinedTip];
		}

		$this->analyse($files, $expected);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return Extension::configs();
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
