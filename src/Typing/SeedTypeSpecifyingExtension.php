<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Typing;

use OriPhpstan\Spaghetti\Includes\IncludeGraph;
use OriPhpstan\Spaghetti\Includes\IncludePathResolver;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use OriPhpstan\Spaghetti\Summary\SummaryValueExtension;
use OriPhpstan\Spaghetti\Summary\TypeDescriptions;
use PhpParser\Node\Expr\Include_;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\Scope;
use PHPStan\Analyser\SpecifiedTypes;
use PHPStan\Analyser\TypeSpecifierContext;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Type\MixedType;
use PHPStan\Type\StaticMethodTypeSpecifyingExtension;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use function in_array;

final class SeedTypeSpecifyingExtension implements StaticMethodTypeSpecifyingExtension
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

	public function getClass(): string
	{
		return Seed::class;
	}

	public function isStaticMethodSupported(
		MethodReflection $staticMethodReflection,
		StaticCall $node,
		TypeSpecifierContext $context
	): bool
	{
		return $node->getAttribute(SeedVisitor::SyntheticAttribute) === true
			&& in_array(
				$staticMethodReflection->getName(),
				[Seed::Enter, Seed::EnterMaybe, Seed::Leave, Seed::LeaveMaybe],
				true,
			);
	}

	/**
	 * @param Scope&DependencyTracker $scope
	 */
	public function specifyTypes(
		MethodReflection $staticMethodReflection,
		StaticCall $node,
		Scope $scope,
		TypeSpecifierContext $context
	): SpecifiedTypes
	{
		$method = $staticMethodReflection->getName();
		$include = $node->getAttribute(SeedVisitor::IncludeAttribute);
		$variables = $include instanceof Include_
			? $this->exitVariables($include, $scope)
			: $this->entryVariables($scope);

		$certain = $method === Seed::Enter || $method === Seed::Leave;
		$sure = [];
		foreach ($variables as $name => [$type, $isCertain]) {
			if (!$include instanceof Include_ && $scope->hasVariableType($name)->yes()) {
				// Declared by the file header: the sites' type overrides it only when it is narrower.
				if (!$certain || !$scope->getVariableType($name)->isSuperTypeOf($type)->yes()) {
					continue;
				}
			} elseif ($isCertain !== $certain) {
				continue;
			}

			$sure['$' . $name] = [new Variable($name), $type];
		}

		return (new SpecifiedTypes($sure))->setAlwaysOverwriteTypes();
	}

	/**
	 * @param Scope&DependencyTracker $scope
	 * @return array<string, array{Type, bool}>
	 */
	private function entryVariables(Scope $scope): array
	{
		if ($scope->getFunction() !== null || $scope->isInAnonymousFunction()) {
			return [];
		}

		$file = $scope->getFile();
		$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::entryKey($file));
		$summary = $this->store->get($file);
		if ($summary === null) {
			return [];
		}

		$variables = [];
		foreach ($summary->entry as $name => [$description, $certain]) {
			$variables[$name] = [$this->descriptions->resolve($description), $certain];
		}

		return $variables;
	}

	/**
	 * @param Scope&DependencyTracker $scope
	 * @return array<string, array{Type, bool}>
	 */
	private function exitVariables(Include_ $include, Scope $scope): array
	{
		$targets = $this->pathResolver->resolve($include->expr, $scope->getFile(), $scope);
		if ($targets === null || $targets === []) {
			return [];
		}

		$variables = [];
		$first = true;
		$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::GraphKey);
		foreach ($targets as $target) {
			$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::exitKey($target));
			$summary = $this->store->get($target);
			$exit = $summary !== null ? $summary->exit : [];
			if ($this->store->isNoOpSite(IncludeGraph::siteKey($scope->getFile(), $include->getStartLine(), $target))) {
				$exit = [];
			}

			if ($exit === null) {
				continue;
			}

			$targetVariables = [];
			foreach ($exit as $name => $variable) {
				$targetVariables[$name] = $variable === null
					? [new MixedType(), true]
					: [$this->descriptions->resolve($variable[0]), $variable[1]];
			}

			if ($first) {
				$variables = $targetVariables;
				$first = false;

				continue;
			}

			foreach ($targetVariables as $name => [$type, $certain]) {
				$variables[$name] = isset($variables[$name])
					? [TypeCombinator::union($variables[$name][0], $type), $variables[$name][1] && $certain]
					: [TypeCombinator::union(
						$scope->hasVariableType($name)->no() ? $type : $scope->getVariableType($name),
						$type,
					), false];
			}

			foreach ($variables as $name => [$type]) {
				if (!isset($targetVariables[$name])) {
					$variables[$name] = [
						TypeCombinator::union(
							$scope->hasVariableType($name)->no() ? $type : $scope->getVariableType($name),
							$type,
						),
						false,
					];
				}
			}
		}

		return $variables;
	}

}
