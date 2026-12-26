<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Rule;

use OriPhpstan\Spaghetti\Includes\IncludePathResolver;
use OriPhpstan\Spaghetti\Includes\SiteFile;
use PhpParser\Node;
use PhpParser\Node\Expr\Include_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * @implements Rule<Include_>
 */
final class IncludeNotDiscoverableRule implements Rule
{

	private const Tip = 'Variables cannot be followed into a file that is not known, and the file is not known to be included here.'
		. ' Use a path made of literal strings, constants and __DIR__, or a variable holding a few literal strings.';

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
		if ($this->pathResolver->resolve($node->expr, $this->siteFile->of($scope), $scope) !== null) {
			return [];
		}

		return [
			RuleErrorBuilder::message('Path of the included file cannot be resolved to specific files.')
				->identifier('orisai.spaghetti.includeNotDiscoverable')
				->tip(self::Tip)
				->build(),
		];
	}

}
