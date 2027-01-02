<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Rule;

use OriPhpstan\Spaghetti\Includes\IncludePathResolver;
use OriPhpstan\Spaghetti\Includes\SiteFile;
use PhpParser\Node;
use PhpParser\Node\Expr\Include_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use function dirname;
use function implode;
use function sprintf;
use function strlen;
use function strpos;
use function strtr;
use function substr;
use const DIRECTORY_SEPARATOR;

/**
 * @implements Rule<Include_>
 */
final class IncludedFileNotFoundRule implements Rule
{

	private IncludePathResolver $pathResolver;

	private SiteFile $siteFile;

	public function __construct(IncludePathResolver $pathResolver, SiteFile $siteFile)
	{
		$this->siteFile = $siteFile;
		$this->pathResolver = $pathResolver;
	}

	public function getNodeType(): string
	{
		return Include_::class;
	}

	public function processNode(Node $node, Scope $scope): array
	{
		$targets = $this->pathResolver->resolve($node->expr, $this->siteFile->of($scope), $scope);
		$missing = $targets === null ? [] : $this->pathResolver->missing(
			$node->expr,
			$this->siteFile->of($scope),
			$scope,
		);
		if ($missing === []) {
			return [];
		}

		$directory = strtr(dirname($this->siteFile->of($scope)), DIRECTORY_SEPARATOR, '/') . '/';
		$paths = [];
		foreach ($missing as $path) {
			$paths[] = strpos(strtr($path, DIRECTORY_SEPARATOR, '/'), $directory) === 0
				? substr($path, strlen($directory))
				: $path;
		}

		$require = $node->type === Include_::TYPE_REQUIRE || $node->type === Include_::TYPE_REQUIRE_ONCE;

		return [
			Findings::message(sprintf(
				$targets === [] ? 'Included file %s does not exist.' : 'Included file %s may not exist: the path may name it.',
				implode(', ', $paths),
			))
				->identifier($targets === []
					? 'orisai.spaghetti.includedFileNotFound'
					: 'orisai.spaghetti.includedFilePossiblyNotFound')
				->tip($require
					? 'A failed require is a fatal error: the script ends here.'
					: 'A failed include emits a warning and gives false; the script continues.')
				->build(),
		];
	}

}
