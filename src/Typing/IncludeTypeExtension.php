<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Typing;

use OriPhpstan\Spaghetti\Includes\IncludePathResolver;
use OriPhpstan\Spaghetti\Includes\SiteFile;
use OriPhpstan\Spaghetti\Summary\SummaryValueExtension;
use OriPhpstan\Spaghetti\Summary\TypeDescriptions;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Include_;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\Scope;
use PHPStan\Type\Constant\ConstantBooleanType;
use PHPStan\Type\ExpressionTypeResolverExtension;
use PHPStan\Type\MixedType;
use PHPStan\Type\NeverType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;

final class IncludeTypeExtension implements ExpressionTypeResolverExtension
{

	private TypeDescriptions $descriptions;

	private IncludePathResolver $pathResolver;

	private IncludeRuns $runs;

	private IncludeContexts $contexts;

	private SiteFile $siteFile;

	public function __construct(
		TypeDescriptions $descriptions,
		IncludePathResolver $pathResolver,
		IncludeRuns $runs,
		IncludeContexts $contexts,
		SiteFile $siteFile
	)
	{
		$this->siteFile = $siteFile;
		$this->contexts = $contexts;
		$this->descriptions = $descriptions;
		$this->pathResolver = $pathResolver;
		$this->runs = $runs;
	}

	/**
	 * @param Scope&DependencyTracker $scope
	 */
	public function getType(Expr $expr, Scope $scope): ?Type
	{
		if (!$expr instanceof Include_) {
			return null;
		}

		$targets = $this->pathResolver->resolve($expr->expr, $this->siteFile->of($scope), $scope);
		if ($targets === null) {
			return null;
		}

		if ($targets === []) {
			return $expr->type === Include_::TYPE_REQUIRE || $expr->type === Include_::TYPE_REQUIRE_ONCE
				? new NeverType(true)
				: new ConstantBooleanType(false);
		}

		$types = [];
		$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::GraphKey);
		foreach ($targets as $target) {
			$runs = $this->runs->of($expr, $target, $scope);
			if ($runs === IncludeRuns::Unfollowed) {
				$types[] = new MixedType();

				continue;
			}

			if ($runs !== IncludeRuns::Runs) {
				$types[] = new ConstantBooleanType(true);
			}

			if ($runs === IncludeRuns::NoOp) {
				continue;
			}

			$result = $this->contexts->at($expr, $target, $scope);
			if ($result === null) {
				return null;
			}

			if ($result['includeType'] !== 'never') {
				$types[] = $this->descriptions->resolve($result['includeType']);
			}
		}

		// The path may name a file that does not exist: include gives false there, require ends the script.
		if (
			$expr->type !== Include_::TYPE_REQUIRE
			&& $expr->type !== Include_::TYPE_REQUIRE_ONCE
			&& $this->pathResolver->missing($expr->expr, $this->siteFile->of($scope), $scope) !== []
		) {
			$types[] = new ConstantBooleanType(false);
		}

		return $types === [] ? new NeverType(true) : TypeCombinator::union(...$types);
	}

}
