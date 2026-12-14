<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Behaviour;

use OrisaiSpaghettiDeclaredClass;
use PHPUnit\Framework\TestCase;
use stdClass;
use Tests\OriPhpstan\Spaghetti\Toolkit\TempDirectory;
use function array_key_exists;
use function array_keys;
use function assert;
use function class_exists;
use function copy;
use function fclose;
use function function_exists;
use function get_defined_vars;
use function gettype;
use function is_int;
use function is_resource;
use function json_encode;
use function mkdir;
use function orisai_spaghetti_declared_function;
use function proc_close;
use function proc_open;
use function restore_error_handler;
use function set_error_handler;
use function stream_get_contents;
use function unlink;
use const E_NOTICE;
use const E_WARNING;
use const PHP_BINARY;
use const PHP_VERSION_ID;

final class IncludeBehaviourTest extends TestCase
{

	private const Fixtures = __DIR__ . '/Fixtures';

	private static ?string $copies = null;

	public function testVariablesFlowIntoTheIncludedFile(): void
	{
		$counter = 7;
		$seen = null;

		include self::Fixtures . '/reads.php';

		self::assertSame(7, $counter);
		self::assertSame([7, false], $seen);
	}

	public function testTheHeaderPhpDocHasNoRuntimeEffect(): void
	{
		$warnings = [];
		set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
			$warnings[] = [$severity, $message];

			return true;
		});
		try {
			$seen = null;
			include self::Fixtures . '/reads.php';
		} finally {
			restore_error_handler();
		}

		self::assertSame([null, false], $seen);
		self::assertSame(
			PHP_VERSION_ID >= 80_000 ? [[E_WARNING, 'Undefined variable $counter']] : [[E_NOTICE, 'Undefined variable: counter']],
			$warnings,
		);
	}

	public function testAssignmentsNewVariablesAndUnsetAreVisibleAfterTheInclude(): void
	{
		$counter = 1;
		$removed = 'removed';
		$object = new stdClass();
		$original = $object;

		include self::Fixtures . '/writes.php';

		$variables = get_defined_vars();
		self::assertSame('changed', $counter);
		self::assertSame('new', $variables['created']);
		self::assertFalse(array_key_exists('removed', $variables));
		self::assertSame('mutated', $original->property);
		self::assertNotSame($original, $object);
	}

	public function testALaterIncludeSeesWhatAnEarlierOneDefinedThoughTheIncluderNeverNamesIt(): void
	{
		self::assertSame(1, include self::Fixtures . '/later_main.php');
	}

	public function testAFileOnlyTestingAVariableCreatesNothing(): void
	{
		$expected = [
			'isset' => 'undefined',
			'empty' => 'undefined',
			'coalesce' => 'undefined',
			'issetOffset' => 'undefined',
			'compacted' => 'undefined',
			'byReference' => 'array',
			'global' => 'NULL',
			'appended' => 'array',
			'offset' => 'array',
			'listed' => 'NULL',
			'foreachValue' => 'integer',
			'caught' => 'object',
			'static' => 'NULL',
			'unset' => 'undefined',
			'definedTested' => 'string',
			'nestedTested' => 'undefined',
			'nestedWritten' => 'integer',
		];
		self::assertSame([0, json_encode($expected)], $this->runScript('script_tests_only.php'));

		set_error_handler(static fn (): bool => true);
		try {
			$definedTested = 'a';
			$nullable = 1;
			include __DIR__ . '/../Typing/Fixtures/WriteSet/tests.php';
			$variables = get_defined_vars();
		} finally {
			restore_error_handler();
		}

		$seen = [];
		foreach (array_keys($expected) as $name) {
			$seen[$name] = array_key_exists($name, $variables) ? gettype($variables[$name]) : 'undefined';
		}

		self::assertSame($expected, $seen);
	}

	public function testUnsetInTheIncludedFileRemovesTheIncludingScopesVariables(): void
	{
		$get = $_GET;
		$post = $_POST;
		$_GET = ['a' => 1, 'b' => 2, 'kept' => 3];
		$_POST = ['c' => 4];
		try {
			$refilled = ['before'];
			$given = 'given';
			$condition = true;
			$conditional = 'conditional';

			include self::Fixtures . '/unsets.php';

			$variables = get_defined_vars();
			self::assertSame(['again'], $refilled);
			self::assertFalse(array_key_exists('handle', $variables));
			self::assertFalse(array_key_exists('given', $variables));
			self::assertFalse(array_key_exists('conditional', $variables));
			self::assertSame(['kept' => 3], $_GET);
			self::assertSame([], $_POST);
		} finally {
			$_GET = $get;
			$_POST = $post;
		}
	}

	public function testReferencesBindTheIncludingScopesVariables(): void
	{
		$target = 'original';

		include self::Fixtures . '/reference.php';

		self::assertSame('bound', $target);
		self::assertSame('bound', get_defined_vars()['bound']);
	}

	public function testReturnValues(): void
	{
		self::assertSame(['value' => 42], include self::Fixtures . '/returns.php');
		self::assertSame(1, include self::Fixtures . '/no_return.php');
		self::assertSame(1, include_once self::Fixtures . '/once.php');
		self::assertTrue(include_once self::Fixtures . '/once.php');
		self::assertTrue(require_once self::Fixtures . '/once.php');
	}

	public function testAnAssignedIncludeRunsTheFileBeforeTheAssignment(): void
	{
		$value = include self::Fixtures . '/assigns_and_returns.php';

		self::assertSame(5, $value);
		self::assertSame(2, get_defined_vars()['other']);
	}

	public function testAFailedIncludeWarnsAndReturnsFalse(): void
	{
		self::assertSame([0, 'false|warning|continued'], $this->runScript('script_failed_include.php'));
	}

	public function testAFailedRequireIsFatal(): void
	{
		[$exitCode, $output] = $this->runScript('script_failed_require.php');

		self::assertSame(255, $exitCode);
		self::assertStringContainsString('Failed opening required', $output);
		self::assertStringNotContainsString('after require', $output);
	}

	public function testExitInTheIncludedFileEndsTheIncludingScript(): void
	{
		self::assertSame([3, 'before exit|'], $this->runScript('script_exit.php'));
	}

	public function testANeverReturningCallInTheIncludedFileEndsTheIncludingScript(): void
	{
		self::assertSame([4, 'before never|'], $this->runScript('script_never.php'));
	}

	public function testIncludesInConditionsAndLoops(): void
	{
		$runs = 0;
		if ($runs > 0) {
			include self::Fixtures . '/counts.php';
		}

		self::assertSame(0, $runs);

		for ($i = 0; $i < 3; $i++) {
			include self::Fixtures . '/counts.php';
			include_once self::Fixtures . '/once_in_loop.php';
		}

		self::assertSame(3, $runs);
		self::assertSame(1, get_defined_vars()['loopOnceRuns']);
	}

	public function testAnIncludeInAFunctionUsesItsLocalScope(): void
	{
		self::assertSame(
			[0, 'does not see outer|inner local|sees outer'],
			$this->runScript('script_scope.php'),
		);
	}

	public function testAnIncludeInAMethodSeesThisAndGlobalAndStaticWorkInTheFunction(): void
	{
		self::assertSame([0, 'renderer|local|2|local|111'], $this->runScript('script_function_scope.php'));
	}

	public function testFunctionsAndClassesTheIncludedFileDeclaresAreGlobal(): void
	{
		include self::Fixtures . '/declares.php';

		self::assertSame('only in the including scope', get_defined_vars()['local']);
		self::assertTrue(function_exists('orisai_spaghetti_declared_function'));
		self::assertSame('declared', orisai_spaghetti_declared_function());
		self::assertTrue(class_exists(OrisaiSpaghettiDeclaredClass::class, false));
	}

	public function testAPlainIncludeCycleRunsTheFilesAgainEachTime(): void
	{
		$visits = [];

		include self::Fixtures . '/cycle_a.php';

		self::assertSame(['a', 'b', 'a', 'b', 'a'], $visits);
	}

	public function testABackEdgeThroughIncludeOnceIsANoOp(): void
	{
		$onceVisits = [];
		$back = null;
		$backToA = null;

		include_once self::Fixtures . '/once_cycle_a.php';

		self::assertSame(['a', 'b'], $onceVisits);
		self::assertSame(1, $back);
		self::assertTrue($backToA);
	}

	public function testIncludeOnceOfTheRunningMainScriptIsANoOp(): void
	{
		self::assertSame([0, 'true'], $this->runScript('script_once_main.php'));
	}

	public function testIncludeOnceSkipsAFileAPlainIncludeAlreadyRan(): void
	{
		include self::Fixtures . '/once_after_plain.php';
		$second = include_once self::Fixtures . '/once_after_plain.php';

		self::assertSame(1, get_defined_vars()['onceAfterPlainRuns']);
		self::assertTrue($second);
	}

	public function testAPlainIncludeRunsAFileIncludeOnceAlreadyRan(): void
	{
		include_once self::Fixtures . '/plain_after_once.php';
		include self::Fixtures . '/plain_after_once.php';

		self::assertSame(2, get_defined_vars()['plainAfterOnceRuns']);
	}

	/**
	 * @return iterable<string, array{bool, int}>
	 */
	public static function provideConditionalIncludeOnce(): iterable
	{
		yield 'included before' => [true, 1];
		yield 'not included before' => [false, 1];
	}

	/**
	 * @dataProvider provideConditionalIncludeOnce
	 */
	public function testWhetherIncludeOnceRunsDependsOnThePath(bool $before, int $runs): void
	{
		$result = $this->conditionalOnce($before);

		self::assertSame($runs, $result['runs']);
		self::assertSame($before ? true : 1, $result['second']);
	}

	/**
	 * @return array{runs: int, second: int|true}
	 */
	private function conditionalOnce(bool $before): array
	{
		$maybeOnceRuns = 0;
		if ($before) {
			// A fresh copy per case: include_once remembers a file for the whole process.
			$file = $this->copy('maybe_once.php', 'before');
			include $file;
		} else {
			$file = $this->copy('maybe_once.php', 'not-before');
		}

		$second = include_once $file;
		assert(is_int($second) || $second === true);
		unlink($file);

		return ['runs' => $maybeOnceRuns, 'second' => $second];
	}

	public function testAConditionalIncludeOnceRunsOneTargetAndALaterIncludeOnceOfTheOtherRuns(): void
	{
		foreach ([true, false] as $first) {
			$a = $this->copy('maybe_once.php', 'conditional-a-' . ($first ? 'first' : 'second'));
			$b = $this->copy('maybe_once.php', 'conditional-b-' . ($first ? 'first' : 'second'));
			$maybeOnceRuns = 0;

			include_once $first ? $a : $b;
			$again = include_once $a;

			self::assertSame($first ? true : 1, $again);
			self::assertSame($first ? 1 : 2, $maybeOnceRuns);
			unlink($a);
			unlink($b);
		}
	}

	private function copy(string $fixture, string $name): string
	{
		$directory = self::$copies ??= TempDirectory::path('include-behaviour');
		@mkdir($directory);
		$copy = $directory . '/' . $name . '.php';
		copy(self::Fixtures . '/' . $fixture, $copy);

		return $copy;
	}

	public function testTheResolutionOrderOfRelativePaths(): void
	{
		self::assertSame(
			[
				0,
				json_encode([
					'bare' => 'path',
					'onlyScript' => 'script',
					'onlyCwd' => 'cwd',
					'dot' => 'cwd-dot',
					'bareWithDotPath' => 'cwd',
					'afterChdir' => 'path',
					'constant' => 'path',
				]),
			],
			$this->runScript('resolution/script/resolve.php', self::Fixtures . '/resolution/cwd'),
		);
	}

	/**
	 * @return array{int, string}
	 */
	private function runScript(string $script, ?string $workingDirectory = null): array
	{
		$process = proc_open(
			[PHP_BINARY, '-d', 'display_errors=stdout', '-d', 'error_reporting=-1', self::Fixtures . '/' . $script],
			[1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
			$pipes,
			$workingDirectory,
		);
		self::assertTrue(is_resource($process));
		$output = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);

		return [proc_close($process), $output];
	}

}
