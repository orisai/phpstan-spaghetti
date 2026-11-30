<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Rule;

use OriPhpstan\Spaghetti\Summary\SummaryStore;
use OriPhpstan\Spaghetti\Summary\SummaryValueExtension;
use OriPhpstan\Spaghetti\Summary\TypeDescriptions;
use OriPhpstan\Spaghetti\Typing\OutputWriters;
use OriPhpstan\Spaghetti\Typing\Seed;
use OriPhpstan\Spaghetti\Typing\SeedEffects;
use OriPhpstan\Spaghetti\Typing\SeedStatement;
use OriPhpstan\Spaghetti\Typing\SeedVisitor;
use PhpParser\Node;
use PhpParser\Node\Expr\Include_;
use PhpParser\Node\Stmt;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;
use function array_keys;
use function array_map;
use function count;
use function implode;
use function sprintf;
use function strlen;
use function strpos;
use function substr;

/**
 * Every include at the top level of an included file whose targets write one of its outputs: the name, the line and
 * position of the include, the type the targets leave and where they write it (null for an include the package cannot
 * follow, which may write every output).
 *
 * @implements Collector<Stmt, list<array{string, int, int, string, string|null}>>
 */
final class HeaderOutputIncludeCollector implements Collector
{

	private const Listed = 3;

	private SummaryStore $store;

	private SeedEffects $effects;

	private TypeDescriptions $descriptions;

	private string $currentWorkingDirectory;

	public function __construct(
		SummaryStore $store,
		SeedEffects $effects,
		TypeDescriptions $descriptions,
		string $currentWorkingDirectory
	)
	{
		$this->store = $store;
		$this->effects = $effects;
		$this->descriptions = $descriptions;
		$this->currentWorkingDirectory = $currentWorkingDirectory;
	}

	public function getNodeType(): string
	{
		return Stmt::class;
	}

	/**
	 * @param Scope&DependencyTracker $scope
	 * @return list<array{string, int, int, string, string|null}>|null
	 */
	public function processNode(Node $node, Scope $scope): ?array
	{
		if (!$node instanceof SeedStatement || $node->seed !== Seed::Leave) {
			return null;
		}

		$include = $node->getAttribute(SeedVisitor::IncludeAttribute);
		if (!$include instanceof Include_ || $include->getAttribute(OutputWriters::IncludeAttribute) === null) {
			return null;
		}

		$file = $scope->getFile();
		$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::headerKey($file));
		$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::entryKey($file));
		$summary = $this->store->get($file);
		if ($summary === null || !$summary->included || $summary->outputs === []) {
			return null;
		}

		$writes = [];
		foreach ($this->effects->includeWrites(
			$include,
			array_keys($summary->outputs),
			$scope,
		) as $name => [, $type, $targets]) {
			if ($type === null) {
				continue;
			}

			$writes[] = [
				$name,
				$include->getStartLine(),
				$include->getStartFilePos(),
				$this->descriptions->describe($type),
				$targets !== null ? $this->writtenBy($name, $targets) : null,
			];
		}

		return $writes !== [] ? $writes : null;
	}

	/**
	 * "included file fill.php on line 2", each target with the lines it last writes the variable on, at most three.
	 *
	 * @param list<string> $targets
	 */
	private function writtenBy(string $name, array $targets): string
	{
		$places = [];
		$listed = 0;
		$more = 0;
		foreach ($targets as $target) {
			$known = $this->store->get($target)->writeLines[$name] ?? [];
			if ($known === []) {
				// A write the summary keeps no line of (a by-reference argument, a write by name).
				if ($listed === self::Listed) {
					$more++;
				} else {
					$listed++;
					$places[] = $this->relative($target);
				}

				continue;
			}

			$lines = [];
			foreach ($known as [$line, $included]) {
				if ($listed === self::Listed) {
					$more++;

					continue;
				}

				$listed++;
				$lines[] = $included === []
					? (string) $line
					: sprintf(
						'%d (an include of %s)',
						$line,
						implode(', ', array_map(fn (string $file): string => $this->relative($file), $included)),
					);
			}

			if ($lines !== []) {
				$places[] = sprintf(
					'%s on %s %s',
					$this->relative($target),
					count($lines) === 1 ? 'line' : 'lines',
					implode(', ', $lines),
				);
			}
		}

		return sprintf(
			'included %s %s%s',
			count($targets) === 1 ? 'file' : 'files',
			implode(', ', $places),
			$more > 0 ? sprintf(' and %d more', $more) : '',
		);
	}

	private function relative(string $file): string
	{
		$base = $this->currentWorkingDirectory . '/';

		return strpos($file, $base) === 0 ? substr($file, strlen($base)) : $file;
	}

}
