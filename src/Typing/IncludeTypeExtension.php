<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Typing;

use OriPhpstan\Spaghetti\Includes\IncludeGraph;
use OriPhpstan\Spaghetti\Includes\IncludePathResolver;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use OriPhpstan\Spaghetti\Summary\SummaryValueExtension;
use OriPhpstan\Spaghetti\Summary\TypeDescriptions;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Include_;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\Scope;
use PHPStan\Type\Constant\ConstantBooleanType;
use PHPStan\Type\ExpressionTypeResolverExtension;
use PHPStan\Type\NeverType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;

final class IncludeTypeExtension implements ExpressionTypeResolverExtension
{

	private SummaryStore $store;

	private TypeDescriptions $descriptions;

	private IncludePathResolver $pathResolver;

	public function __construct(SummaryStore $store, TypeDescriptions $descriptions, IncludePathResolver $pathResolver)
	{
		$this->store = $store;
		$this->descriptions = $descriptions;
		$this->pathResolver = $pathResolver;
	}

	/**
	 * @param Scope&DependencyTracker $scope
	 */
	public function getType(Expr $expr, Scope $scope): ?Type
	{
		if (!$expr instanceof Include_) {
			return null;
		}

		$targets = $this->pathResolver->resolve($expr->expr, $scope->getFile(), $scope);
		if ($targets === null || $targets === []) {
			return null;
		}

		$types = [];
		$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::GraphKey);
		foreach ($targets as $target) {
			if ($this->store->isNoOpSite(IncludeGraph::siteKey($scope->getFile(), $expr->getStartLine(), $target))) {
				$types[] = new ConstantBooleanType(true);

				continue;
			}

			$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::exitKey($target));
			$summary = $this->store->get($target);
			if ($summary === null) {
				return null;
			}

			if ($summary->includeType !== 'never') {
				$types[] = $this->descriptions->resolve($summary->includeType);
			}
		}

		return $types === [] ? new NeverType(true) : TypeCombinator::union(...$types);
	}

}
