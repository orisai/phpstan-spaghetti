<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Typing;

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
use PHPStan\Analyser\TypeSpecifier;
use PHPStan\Analyser\TypeSpecifierAwareExtension;
use PHPStan\Analyser\TypeSpecifierContext;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Type\Constant\ConstantBooleanType;
use PHPStan\Type\MixedType;
use PHPStan\Type\StaticMethodTypeSpecifyingExtension;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use function count;
use function in_array;

final class SeedTypeSpecifyingExtension implements StaticMethodTypeSpecifyingExtension, TypeSpecifierAwareExtension
{

	private SummaryStore $store;

	private TypeDescriptions $descriptions;

	private IncludePathResolver $pathResolver;

	private IncludeRuns $runs;

	private TypeSpecifier $typeSpecifier;

	public function __construct(
		SummaryStore $store,
		TypeDescriptions $descriptions,
		IncludePathResolver $pathResolver,
		IncludeRuns $runs
	)
	{
		$this->store = $store;
		$this->descriptions = $descriptions;
		$this->pathResolver = $pathResolver;
		$this->runs = $runs;
	}

	public function setTypeSpecifier(TypeSpecifier $typeSpecifier): void
	{
		$this->typeSpecifier = $typeSpecifier;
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
			$flag = OnceFlags::fileOf($name);
			if ($flag === null && !$include instanceof Include_ && $scope->hasVariableType($name)->yes()) {
				// Declared by the file header: the sites' type overrides it only when it is narrower.
				if (!$certain || !$scope->getVariableType($name)->isSuperTypeOf($type)->yes()) {
					continue;
				}
			} elseif ($isCertain !== $certain) {
				continue;
			}

			$created = $this->typeSpecifier->create(
				$flag !== null ? OnceFlags::expression($flag) : new Variable($name),
				$type,
				TypeSpecifierContext::createTrue(),
				$scope,
			);
			foreach ($created->getSureTypes() as $key => $sureType) {
				$sure[$key] = $sureType;
			}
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
		$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::GraphKey);
		$summary = $this->store->get($file);
		$variables = [];
		if ($summary === null || $summary->sites === []) {
			foreach ($this->store->getOnceTargets() as $target) {
				$variables[OnceFlags::variableName($target)] = [new ConstantBooleanType(false), true];
			}

			return $variables;
		}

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

		$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::GraphKey);
		$onceTargets = $this->store->getOnceTargets();
		$perTarget = [];
		foreach ($targets as $target) {
			$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::exitKey($target));
			$summary = $this->store->get($target);
			$exit = $summary !== null ? $summary->exit : [];
			$runs = $this->runs->of($include, $target, $scope);
			if ($exit === null && $runs === IncludeRuns::Runs) {
				continue;
			}

			$targetVariables = [];
			if ($runs !== IncludeRuns::NoOp) {
				foreach ($exit ?? [] as $name => $variable) {
					if ($name === $include->getAttribute(SeedVisitor::AssignedAttribute)) {
						continue;
					}

					$targetVariables[$name] = $variable === null
						? [new MixedType(), $runs === IncludeRuns::Runs]
						: [$this->descriptions->resolve($variable[0]), $variable[1] && $runs === IncludeRuns::Runs];
				}
			}

			if (in_array($target, $onceTargets, true)) {
				$targetVariables[OnceFlags::variableName($target)] = [new ConstantBooleanType(true), true];
			}

			$perTarget[] = $targetVariables;
		}

		return $this->mergeTargets($perTarget, $scope);
	}

	/**
	 * @param list<array<string, array{Type, bool}>> $perTarget
	 * @return array<string, array{Type, bool}>
	 */
	private function mergeTargets(array $perTarget, Scope $scope): array
	{
		if ($perTarget === []) {
			return [];
		}

		if (count($perTarget) === 1) {
			return $perTarget[0];
		}

		$merged = [];
		foreach ($perTarget as $targetVariables) {
			foreach ($targetVariables as $name => [$type, $certain]) {
				$merged[$name] = isset($merged[$name])
					? [TypeCombinator::union($merged[$name][0], $type), $merged[$name][1] && $certain]
					: [$type, $certain];
			}
		}

		foreach ($perTarget as $targetVariables) {
			foreach ($merged as $name => [$type]) {
				if (isset($targetVariables[$name])) {
					continue;
				}

				$before = OnceFlags::fileOf($name) === null && !$scope->hasVariableType($name)->no()
					? $scope->getVariableType($name)
					: $type;
				$merged[$name] = [TypeCombinator::union($before, $type), false];
			}
		}

		return $merged;
	}

}
