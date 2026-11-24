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
use PHPStan\Node\IssetExpr;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Type\Constant\ConstantBooleanType;
use PHPStan\Type\MixedType;
use PHPStan\Type\NeverType;
use PHPStan\Type\StaticMethodTypeSpecifyingExtension;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use function count;
use function in_array;

/**
 * @phpstan-type Effect array{Type|null, bool, bool}
 */
final class SeedTypeSpecifyingExtension implements StaticMethodTypeSpecifyingExtension, TypeSpecifierAwareExtension
{

	private SummaryStore $store;

	private TypeDescriptions $descriptions;

	private IncludePathResolver $pathResolver;

	private IncludeRuns $runs;

	private TypeSpecifier $typeSpecifier;

	/** @var HeaderPrecedence::Header|HeaderPrecedence::Site */
	private string $headerPrecedence;

	public function __construct(
		SummaryStore $store,
		TypeDescriptions $descriptions,
		IncludePathResolver $pathResolver,
		IncludeRuns $runs,
		string $headerPrecedence
	)
	{
		$this->headerPrecedence = HeaderPrecedence::from($headerPrecedence);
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
				[Seed::Enter, Seed::EnterMaybe, Seed::Leave, Seed::LeaveMaybe, Seed::LeaveFlags],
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

		$certain = $method === Seed::Enter || $method === Seed::Leave || $method === Seed::LeaveFlags;
		$sure = [];
		$sureNot = [];
		foreach ($variables as $name => [$type, $isCertain, $mayUnset]) {
			$flag = OnceFlags::fileOf($name);
			if ($include instanceof Include_ && ($flag !== null) !== ($method === Seed::LeaveFlags)) {
				continue;
			}

			if ($flag === null && !$include instanceof Include_ && $scope->hasVariableType($name)->yes()) {
				// Declared by the file header.
				if (
					$this->headerPrecedence === HeaderPrecedence::Header
					|| !$certain
					|| $type === null
					|| !$scope->getVariableType($name)->isSuperTypeOf($type)->yes()
				) {
					continue;
				}
			} elseif ($mayUnset && !$certain) {
				$type = null;
			} elseif ($isCertain !== $certain) {
				continue;
			}

			$expr = $flag !== null ? OnceFlags::expression($flag) : new Variable($name);
			// An unset variable is never at first, so a read is an error should removing it below stop working.
			$assigned = $this->typeSpecifier->create(
				$expr,
				$type ?? new NeverType(),
				TypeSpecifierContext::createTrue(),
				$scope,
			);
			foreach ($assigned->getSureTypes() as $key => $sureType) {
				$sure[$key] = $sureType;
			}

			if ($type !== null) {
				continue;
			}

			$removed = $this->typeSpecifier->create(
				new IssetExpr($expr),
				new MixedType(),
				TypeSpecifierContext::createFalse(),
				$scope,
			);
			foreach ($removed->getSureNotTypes() as $key => $sureNotType) {
				$sureNot[$key] = $sureNotType;
			}
		}

		return (new SpecifiedTypes($sure, $sureNot))->setAlwaysOverwriteTypes();
	}

	/**
	 * @param Scope&DependencyTracker $scope
	 * @return array<string, Effect>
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
				$variables[OnceFlags::variableName($target)] = [new ConstantBooleanType(false), true, false];
			}

			return $variables;
		}

		foreach ($summary->entry as $name => [$description, $certain]) {
			$variables[$name] = [$this->descriptions->resolve($description), $certain, false];
		}

		return $variables;
	}

	/**
	 * @param Scope&DependencyTracker $scope
	 * @return array<string, Effect>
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

					if ($variable === null) {
						$targetVariables[$name] = [null, $runs === IncludeRuns::Runs, false];
					} elseif ($runs === IncludeRuns::Runs) {
						$targetVariables[$name] = [$this->descriptions->resolve(
							$variable[0],
						), $variable[1] || $variable[2], $variable[2]];
					} else {
						$targetVariables[$name] = $variable[2]
							? [null, false, false]
							: [$this->descriptions->resolve($variable[0]), false, false];
					}
				}
			}

			if (in_array($target, $onceTargets, true)) {
				$targetVariables[OnceFlags::variableName($target)] = [new ConstantBooleanType(true), true, false];
			}

			$perTarget[] = $targetVariables;
		}

		return $this->mergeTargets($perTarget, $scope);
	}

	/**
	 * @param list<array<string, Effect>> $perTarget
	 * @return array<string, Effect>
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
			foreach ($targetVariables as $name => $variable) {
				$merged[$name] = isset($merged[$name]) ? self::union($merged[$name], $variable) : $variable;
			}
		}

		foreach ($perTarget as $targetVariables) {
			foreach ($merged as $name => [$type]) {
				if (isset($targetVariables[$name])) {
					continue;
				}

				if ($type === null) {
					$merged[$name] = [null, false, false];

					continue;
				}

				$before = OnceFlags::fileOf($name) === null && !$scope->hasVariableType($name)->no()
					? $scope->getVariableType($name)
					: $type;
				$merged[$name] = [TypeCombinator::union($before, $type), false, false];
			}
		}

		return $merged;
	}

	/**
	 * @param Effect $a
	 * @param Effect $b
	 * @return Effect
	 */
	private static function union(array $a, array $b): array
	{
		if ($a[0] === null && $b[0] === null) {
			return [null, $a[1] && $b[1], false];
		}

		if ($a[0] === null || $b[0] === null) {
			return [$a[0] ?? $b[0], true, true];
		}

		return [TypeCombinator::union($a[0], $b[0]), $a[1] && $b[1], $a[2] || $b[2]];
	}

}
