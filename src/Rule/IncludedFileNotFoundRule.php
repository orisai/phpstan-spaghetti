<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Rule;

use OriPhpstan\Spaghetti\Includes\IncludePathResolver;
use PhpParser\Node;
use PhpParser\Node\Expr\Include_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use function dirname;
use function implode;
use function sprintf;
use function strlen;
use function strpos;
use function substr;

/**
 * @implements Rule<Include_>
 */
final class IncludedFileNotFoundRule implements Rule
{

	private IncludePathResolver $pathResolver;

	public function __construct(IncludePathResolver $pathResolver)
	{
		$this->pathResolver = $pathResolver;
	}

	public function getNodeType(): string
	{
		return Include_::class;
	}

	public function processNode(Node $node, Scope $scope): array
	{
		if ($this->pathResolver->resolve($node->expr, $scope->getFile(), $scope) !== []) {
			return [];
		}

		$directory = dirname($scope->getFile()) . '/';
		$paths = [];
		foreach ($this->pathResolver->fold($node->expr, $scope->getFile(), $scope) ?? [] as $path) {
			$paths[] = strpos($path, $directory) === 0 ? substr($path, strlen($directory)) : $path;
		}

		$require = $node->type === Include_::TYPE_REQUIRE || $node->type === Include_::TYPE_REQUIRE_ONCE;

		return [
			RuleErrorBuilder::message(sprintf('Included file %s does not exist.', implode(', ', $paths)))
				->identifier('orisai.spaghetti.includedFileNotFound')
				->tip($require
					? 'A failed require is a fatal error: the script ends here.'
					: 'A failed include emits a warning and gives false; the script continues.')
				->build(),
		];
	}

}
