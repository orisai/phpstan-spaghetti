<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Benchmark;

use Closure;
use LogicException;
use Tally\Attribute\Before;
use Tally\Attribute\DataProvider;
use Tally\ScratchDirectory;
use function error_reporting;
use function gc_disable;
use const E_ALL;
use const E_DEPRECATED;

/**
 * Analyses a generated application in one process, the build of the summaries included, and returns the number of the
 * analysed files and of the errors. Only that is counted: before it, a small application analysed in all three ways
 * loads the code, and the container is booted.
 */
final class AnalysisBench
{

	public const Sizes = [14, 10, 8, 12];

	private const WarmupSizes = [3, 8, 3, 4];

	/** @var (Closure(): array{int, int})|null */
	private ?Closure $analyse = null;

	private ScratchDirectory $scratch;

	public function __construct(ScratchDirectory $scratch)
	{
		$this->scratch = $scratch;
	}

	/**
	 * @return iterable<string, array{bool, string|null}> whether an analysis ran before, and the file edited after it
	 */
	public static function runs(): iterable
	{
		yield 'cold' => [false, null];
		yield 'warm' => [true, null];
		yield 'edited-page' => [true, 'app/page_3.php'];
		yield 'edited-template' => [true, 'app/template/header.php'];
	}

	#[Before]
	public function boot(bool $analysed, ?string $edited): void
	{
		// like bin/phpstan
		error_reporting(E_ALL & ~E_DEPRECATED);
		gc_disable();

		$warmup = new BenchProject($this->scratch->path() . '/warmup', self::WarmupSizes);
		$warmup->write();
		$warmup->forget();
		$warmup->analyse($warmup->boot());
		$warmup->analyse($warmup->boot());
		$warmup->edit('app/template/header.php');
		$warmup->analyse($warmup->boot());

		$project = new BenchProject($this->scratch->path() . '/application', self::Sizes);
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
	 * @return array{int, int}
	 */
	#[DataProvider('runs')]
	public function benchAnalyse(bool $analysed, ?string $edited): array
	{
		if ($this->analyse === null) {
			throw new LogicException('boot() did not run.');
		}

		return ($this->analyse)();
	}

}
