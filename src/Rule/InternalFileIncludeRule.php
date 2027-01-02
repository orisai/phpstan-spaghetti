<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Rule;

use OriPhpstan\Spaghetti\Includes\IncludePathResolver;
use OriPhpstan\Spaghetti\Includes\SiteFile;
use OriPhpstan\Spaghetti\Seam\Packages;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use OriPhpstan\Spaghetti\Summary\SummaryValueExtension;
use PhpParser\Node;
use PhpParser\Node\Expr\Include_;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use function sprintf;
use function strlen;
use function strpos;
use function substr;

/**
 * An include of a file another package marks `@internal`.
 *
 * @implements Rule<Include_>
 */
final class InternalFileIncludeRule implements Rule
{

	private SummaryStore $store;

	private IncludePathResolver $pathResolver;

	private Packages $packages;

	private string $currentWorkingDirectory;

	private SiteFile $siteFile;

	public function __construct(
		SummaryStore $store,
		IncludePathResolver $pathResolver,
		Packages $packages,
		string $currentWorkingDirectory,
		SiteFile $siteFile
	)
	{
		$this->store = $store;
		$this->pathResolver = $pathResolver;
		$this->packages = $packages;
		$this->currentWorkingDirectory = $currentWorkingDirectory;
		$this->siteFile = $siteFile;
	}

	public function getNodeType(): string
	{
		return Include_::class;
	}

	/**
	 * @param Scope&DependencyTracker $scope
	 */
	public function processNode(Node $node, Scope $scope): array
	{
		$file = $this->siteFile->of($scope);
		$errors = [];
		foreach ($this->pathResolver->resolve($node->expr, $file, $scope) ?? [] as $target) {
			$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::headerKey($target));
			if (!$this->store->isInternal($target)) {
				continue;
			}

			$package = $this->packages->packageOf($target);
			if ($package === $this->packages->packageOf($file)) {
				continue;
			}

			$errors[] = Findings::message(sprintf(
				'Included file %s is internal to %s.',
				$this->relative($target),
				$package === null ? 'the project' : 'package ' . $package,
			))
				->identifier('orisai.spaghetti.includedFileInternal')
				->tip('The file is marked @internal: another version of its package may change or remove it.')
				->build();
		}

		return $errors;
	}

	private function relative(string $file): string
	{
		$base = $this->currentWorkingDirectory . '/';

		return strpos($file, $base) === 0 ? substr($file, strlen($base)) : $file;
	}

}
