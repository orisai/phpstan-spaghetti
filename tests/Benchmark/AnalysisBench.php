<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Benchmark;

use Closure;
use LogicException;
use Tally\Attribute\Before;
use Tally\Attribute\DataProvider;
use Tally\Attribute\ExpectedFor;
use Tally\ScratchDirectory;
use function error_reporting;
use function gc_disable;
use const E_ALL;
use const E_DEPRECATED;

/**
 * Counts an analysis of a generated application in one process, the build of the summaries included
 * (docs/internals/performance.md).
 */
final class AnalysisBench
{

	public const Sizes = [14, 10, 8, 12];

	/** Lines, included parts and variables each part defines. */
	public const LongScriptSizes = [1_500, 16, 30];

	private const WarmupSizes = [3, 8, 3, 4];

	/** @var (Closure(): array{int, int})|null */
	private ?Closure $analyse = null;

	private ScratchDirectory $scratch;

	public function __construct(ScratchDirectory $scratch)
	{
		$this->scratch = $scratch;
	}

	/**
	 * @return iterable<string, array{bool, string|null, bool}> whether an analysis ran before, the file edited
	 *     after it, and whether the long script is analysed in place of the application
	 */
	public static function runs(): iterable
	{
		yield 'cold' => [false, null, false];
		yield 'warm' => [true, null, false];
		yield 'edited-page' => [true, 'app/page_3.php', false];
		yield 'edited-template' => [true, 'app/template/header.php', false];
		yield 'long-script' => [false, null, true];
	}

	#[Before]
	public function boot(bool $analysed, ?string $edited, bool $longScript): void
	{
		// like bin/phpstan
		error_reporting(E_ALL & ~E_DEPRECATED);
		gc_disable();

		$warmup = new BenchProject(
			$this->scratch->path() . '/warmup',
			LegacyApplication::files(...self::WarmupSizes),
		);
		$warmup->write();
		$warmup->forget();
		$warmup->analyse($warmup->boot());
		$warmup->analyse($warmup->boot());
		$warmup->edit('app/template/header.php');
		$warmup->analyse($warmup->boot());

		$project = $longScript
			? new BenchProject($this->scratch->path() . '/script', LongScript::files(...self::LongScriptSizes))
			: new BenchProject($this->scratch->path() . '/application', LegacyApplication::files(...self::Sizes));
		$project->write();
		$project->forget();
		if ($analysed) {
			if (!$project->isKept()) {
				$project->analyse($project->boot());
				$project->keep();
			}

			$project->resume();
		}

		if ($edited !== null) {
			$project->edit($edited);
		}

		$container = $project->boot();
		$this->analyse = static fn (): array => $project->analyse($container);
	}

	/**
	 * @return array{int, int} the number of the analysed files and of the errors
	 */
	#[DataProvider('runs')]
	#[ExpectedFor(dataSet: 'cold', instructions: '24.86B', cycles: '31.14B', memory: '46.02MiB')]
	#[ExpectedFor(dataSet: 'edited-page', instructions: '8.003B', cycles: '10.31B', memory: '32.08MiB')]
	#[ExpectedFor(dataSet: 'edited-template', instructions: '12.60B', cycles: '16.15B', memory: '32.29MiB')]
	#[ExpectedFor(dataSet: 'long-script', instructions: '24.00B', cycles: '28.22B', memory: '109.1MiB')]
	#[ExpectedFor(dataSet: 'warm', instructions: '6.512B', cycles: '8.359B', memory: '29.57MiB')]
	public function benchAnalyse(bool $analysed, ?string $edited, bool $longScript): array
	{
		if ($this->analyse === null) {
			throw new LogicException('boot() did not run.');
		}

		return ($this->analyse)();
	}

}
