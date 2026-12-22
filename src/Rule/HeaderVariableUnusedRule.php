<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Rule;

use OriPhpstan\Spaghetti\Includes\SiteFile;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use OriPhpstan\Spaghetti\Summary\SummaryValueExtension;
use PhpParser\Node;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\Scope;
use PHPStan\Node\FileNode;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use function array_slice;
use function count;
use function implode;
use function sprintf;
use function strlen;
use function strpos;
use function substr;

/**
 * @implements Rule<FileNode>
 */
final class HeaderVariableUnusedRule implements Rule
{

	private const NamedIncludes = 3;

	private SummaryStore $store;

	private string $currentWorkingDirectory;

	public function __construct(SummaryStore $store, string $currentWorkingDirectory)
	{
		$this->currentWorkingDirectory = $currentWorkingDirectory;
		$this->store = $store;
	}

	public function getNodeType(): string
	{
		return FileNode::class;
	}

	/**
	 * @param Scope&DependencyTracker $scope
	 */
	public function processNode(Node $node, Scope $scope): array
	{
		$file = SiteFile::of($scope);
		$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::headerKey($file));
		$summary = $this->store->get($file);
		if ($summary === null) {
			return [];
		}

		$errors = [];
		foreach ($summary->header as $name => [, $line, $read]) {
			if ($read) {
				continue;
			}

			if ($summary->unresolvedReaders !== []) {
				$errors[] = $this->notJudged($name, $line, $summary->unresolvedReaders);

				continue;
			}

			$errors[] = RuleErrorBuilder::message(sprintf(
				'Variable $%s declared by the file header is never read by the file or the files it includes.',
				$name,
			))
				->identifier('orisai.spaghetti.headerVariableUnused')
				->line($line)
				->tip(
					'The tag can be removed; while it declares the variable, every include site still has to pass it.',
				)
				->build();
		}

		return $errors;
	}

	/**
	 * @param non-empty-list<array{string, int}> $includes
	 */
	private function notJudged(string $name, int $line, array $includes): IdentifierRuleError
	{
		$named = [];
		foreach (array_slice($includes, 0, self::NamedIncludes) as [$file, $includeLine]) {
			$named[] = sprintf('%s on line %d', $this->relative($file), $includeLine);
		}

		$more = count($includes) - count($named);

		return RuleErrorBuilder::message(sprintf(
			'Variable $%s declared by the file header is not read by the known code, but the %s in %s%s cannot be resolved'
			. ' to a file, which may read it through global.',
			$name,
			count($includes) === 1 ? 'include' : 'includes',
			implode(', ', $named),
			$more > 0 ? sprintf(' and %d more', $more) : '',
		))
			->identifier('orisai.spaghetti.headerVariableReadsOpaque')
			->line($line)
			->tip(
				'Whether the variable is used is not judged. Resolve the include path, or remove the tag if nothing included'
				. ' there reads the variable.',
			)
			->build();
	}

	private function relative(string $file): string
	{
		$base = $this->currentWorkingDirectory . '/';

		return strpos($file, $base) === 0 ? substr($file, strlen($base)) : $file;
	}

}
