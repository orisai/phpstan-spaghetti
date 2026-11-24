<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Behaviour;

use OrisaiSpaghettiDeclaredClass;
use PHPUnit\Framework\TestCase;
use stdClass;
use function array_key_exists;
use function class_exists;
use function fclose;
use function function_exists;
use function get_defined_vars;
use function is_resource;
use function orisai_spaghetti_declared_function;
use function proc_close;
use function proc_open;
use function restore_error_handler;
use function set_error_handler;
use function stream_get_contents;
use const E_NOTICE;
use const E_WARNING;
use const PHP_BINARY;
use const PHP_VERSION_ID;

final class IncludeBehaviourTest extends TestCase
{

	private const Fixtures = __DIR__ . '/Fixtures';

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

	/**
	 * @return array{int, string}
	 */
	private function runScript(string $script): array
	{
		$process = proc_open(
			[PHP_BINARY, '-d', 'display_errors=stdout', '-d', 'error_reporting=-1', self::Fixtures . '/' . $script],
			[1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
			$pipes,
		);
		self::assertTrue(is_resource($process));
		$output = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);

		return [proc_close($process), $output];
	}

}
