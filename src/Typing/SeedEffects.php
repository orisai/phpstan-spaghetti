<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Typing;

use OriPhpstan\Spaghetti\Includes\IncludePathResolver;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use OriPhpstan\Spaghetti\Summary\SummaryValueExtension;
use OriPhpstan\Spaghetti\Summary\TypeDescriptions;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Include_;
use PhpParser\Node\Expr\Variable;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\Scope;
use PHPStan\Analyser\SpecifiedTypes;
use PHPStan\Analyser\TypeSpecifier;
use PHPStan\Analyser\TypeSpecifierContext;
use PHPStan\Node\IssetExpr;
use PHPStan\Type\Constant\ConstantBooleanType;
use PHPStan\Type\Constant\ConstantIntegerType;
use PHPStan\Type\MixedType;
use PHPStan\Type\NeverType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use function array_keys;
use function count;
use function in_array;

/**
 * @phpstan-type Effect array{Type|null, bool, bool}
 */
final class SeedEffects
{

	private SummaryStore $store;

	private TypeDescriptions $descriptions;

	private IncludePathResolver $pathResolver;

	private IncludeRuns $runs;

	private TypeSpecifier $typeSpecifier;

	private IncludeContexts $contexts;

	public function __construct(
		SummaryStore $store,
		TypeDescriptions $descriptions,
		IncludePathResolver $pathResolver,
		IncludeRuns $runs,
		TypeSpecifier $typeSpecifier,
		IncludeContexts $contexts
	)
	{
		$this->contexts = $contexts;
		$this->typeSpecifier = $typeSpecifier;
		$this->store = $store;
		$this->descriptions = $descriptions;
		$this->pathResolver = $pathResolver;
		$this->runs = $runs;
	}

	/**
	 * The variables a marker assigns and removes; null for a marker without effects.
	 *
	 * @param Scope&DependencyTracker $scope
	 */
	public function specify(string $method, ?Include_ $include, Scope $scope): ?SpecifiedTypes
	{
		if (!in_array(
			$method,
			[Seed::Enter, Seed::EnterMaybe, Seed::Leave, Seed::LeaveMaybe, Seed::LeaveFlags],
			true,
		)) {
			return null;
		}

		$variables = $include !== null
			? $this->exitVariables($include, $scope)
			: $this->entryVariables($scope);

		$certain = $method === Seed::Enter || $method === Seed::Leave || $method === Seed::LeaveFlags;
		$sure = [];
		$sureNot = [];
		foreach ($variables as $name => [$type, $isCertain, $mayUnset]) {
			$flag = OnceFlags::fileOf($name);
			if ($include !== null && ($flag !== null) !== ($method === Seed::LeaveFlags)) {
				continue;
			}

			if ($flag === null && $include === null && $scope->hasVariableType($name)->yes()) {
				// Declared by the file header, the file's contract: the include sites are checked against it.
				continue;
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
	 * After a top-level statement naming optional inputs: an input the statement left certainly defined for the first
	 * time, which PHPStan reads as mixed, has the declared type the statement kept (without null, or without the falsy
	 * values for a statement testing it with empty(), ! or ?:) joined with the defaults it may assign.
	 *
	 * @param array<string, array{list<Expr>, bool, bool}> $defaults
	 * @param Scope&DependencyTracker $scope
	 */
	public function defaulted(array $defaults, Scope $scope): ?SpecifiedTypes
	{
		if ($scope->getFunction() !== null || $scope->isInAnonymousFunction()) {
			return null;
		}

		$file = $scope->getFile();
		$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::headerKey($file));
		$summary = $this->store->get($file);
		if ($summary === null || !$summary->included) {
			return null;
		}

		$sure = [];
		foreach ($defaults as $name => [$values, $falsy, $guarded]) {
			$pending = OptionalDefaults::expression($name);
			if (
				!in_array($name, $summary->optional, true)
				|| $scope->getType($pending)->isFalse()->yes()
				|| (!$guarded && !$scope->hasVariableType($name)->yes())
			) {
				continue;
			}

			$specified = [$this->typeSpecifier->create(
				$pending,
				new ConstantBooleanType(false),
				TypeSpecifierContext::createTrue(),
				$scope,
			)];
			if ($scope->getVariableType($name) instanceof MixedType) {
				$declared = $this->descriptions->resolve($summary->header[$name][0]);
				$type = $falsy ? TypeCombinator::removeFalsey($declared) : TypeCombinator::removeNull($declared);
				foreach ($values as $value) {
					$type = TypeCombinator::union($type, $scope->getType($value));
				}

				$specified[] = $this->typeSpecifier->create(
					new Variable($name),
					$type,
					TypeSpecifierContext::createTrue(),
					$scope,
				);
			}

			foreach ($specified as $types) {
				foreach ($types->getSureTypes() as $key => $sureType) {
					$sure[$key] = $sureType;
				}
			}
		}

		return $sure !== [] ? (new SpecifiedTypes($sure, []))->setAlwaysOverwriteTypes() : null;
	}

	/**
	 * The last write of an output on the path: this one, or for a write that only may happen, this one or those before.
	 *
	 * @param array{string, int, bool} $write
	 */
	public function wrote(array $write, Scope $scope): SpecifiedTypes
	{
		[$name, $position, $overwrites] = $write;
		$expr = OutputWriters::expression($name);
		$type = new ConstantIntegerType($position);
		if (!$overwrites) {
			$before = $scope->getType($expr);
			if ($before->isConstantScalarValue()->yes()) {
				$type = TypeCombinator::union($before, $type);
			}
		}

		return $this->typeSpecifier->create($expr, $type, TypeSpecifierContext::createTrue(), $scope)
			->setAlwaysOverwriteTypes();
	}

	/**
	 * What an include writes of a file's outputs: per name whether every target writes it on every path back to the
	 * includer, the type the targets leave it with, and the targets that may write it (null: an include the package
	 * cannot follow, which may write each of them with anything).
	 *
	 * @param list<string> $names
	 * @param Scope&DependencyTracker $scope
	 * @return array<string, array{bool, Type|null, list<string>|null}>
	 */
	public function includeWrites(Include_ $include, array $names, Scope $scope): array
	{
		if ($this->store->isBuilding() || $scope->getFunction() !== null || $scope->isInAnonymousFunction()) {
			return [];
		}

		$file = $scope->getFile();
		$targets = $this->pathResolver->resolve($include->expr, $file, $scope);
		$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::GraphKey);
		$require = $include->type === Include_::TYPE_REQUIRE || $include->type === Include_::TYPE_REQUIRE_ONCE;
		if ($targets === null || $targets === []) {
			// Where the include sets the flag of an include the package cannot follow (exitVariables()).
			if (
				($targets === [] && $require)
				|| !in_array(OnceFlags::Unresolved, $this->store->getOnceTargets(), true)
			) {
				return [];
			}

			$writes = [];
			foreach ($names as $name) {
				$writes[$name] = [false, new MixedType(), null];
			}

			return $writes;
		}

		$everyPath = $require || $this->pathResolver->missing($include->expr, $file, $scope) === [];
		$perTarget = [];
		foreach ($targets as $target) {
			$runs = $this->runs->of($include, $target, $scope);
			if ($runs === IncludeRuns::Unfollowed || $runs === IncludeRuns::NoOp) {
				$everyPath = false;

				continue;
			}

			$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::headerKey($target));
			$summary = $this->store->get($target);
			$foreign = $summary === null ? $this->store->foreign($target) : null;
			$result = $this->contexts->after($include, $target, $scope);
			$exit = $result !== null ? $result['exit'] ?? [] : [];
			foreach ($names as $name) {
				if ($summary !== null) {
					$declared = isset($summary->outputs[$name]);
					if (!$declared && $summary->writes !== null && !in_array($name, $summary->writes, true)) {
						continue;
					}

					$certain = $declared || in_array($name, $summary->certainWrites, true);
				} elseif ($foreign !== null && isset($foreign['outputs'][$name])) {
					$certain = true;
				} else {
					continue;
				}

				$left = $exit[$name] ?? null;
				$perTarget[$name][$target] = [
					$certain && $runs === IncludeRuns::Runs,
					$left !== null ? $this->descriptions->resolve($left[0]) : null,
				];
			}
		}

		$writes = [];
		foreach ($perTarget as $name => $byTarget) {
			$certain = $everyPath && count($byTarget) === count($targets);
			$type = null;
			foreach ($byTarget as [$targetCertain, $targetType]) {
				$certain = $certain && $targetCertain;
				if ($targetType !== null) {
					$type = $type !== null ? TypeCombinator::union($type, $targetType) : $targetType;
				}
			}

			$writes[$name] = [$certain, $type, array_keys($byTarget)];
		}

		return $writes;
	}

	/**
	 * The include as the last write of the outputs its targets write: in place of the writes before for what every
	 * target certainly writes, besides them for what one may write.
	 *
	 * @param list<string> $names
	 * @param Scope&DependencyTracker $scope
	 */
	public function wroteByInclude(Include_ $include, array $names, Scope $scope): ?SpecifiedTypes
	{
		$sure = [];
		foreach ($this->includeWrites($include, $names, $scope) as $name => [$certain]) {
			foreach ($this->wrote(
				[$name, $include->getStartFilePos(), $certain],
				$scope,
			)->getSureTypes() as $key => $type) {
				$sure[$key] = $type;
			}
		}

		return $sure !== [] ? (new SpecifiedTypes($sure, []))->setAlwaysOverwriteTypes() : null;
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
		if ($summary === null || !$summary->included) {
			foreach ($this->store->getOnceTargets() as $target) {
				$variables[OnceFlags::variableName($target)] = [new ConstantBooleanType(false), true, false];
			}

			return $variables;
		}

		foreach ($summary->entry as $name => [$description, $certain]) {
			$variables[$name] = [$this->descriptions->resolve($description), $certain, false];
		}

		// An optional input is possibly defined, with the declared type, whatever the include sites pass.
		foreach ($summary->optional as $name) {
			$variables[$name] = [$this->descriptions->resolve($summary->header[$name][0]), false, false];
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
		$onceTargets = $this->store->getOnceTargets();
		$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::GraphKey);
		// An include the package cannot follow may define or overwrite anything; later findings are not certain.
		$unresolved = in_array(OnceFlags::Unresolved, $onceTargets, true)
			? [OnceFlags::variableName(OnceFlags::Unresolved) => [new ConstantBooleanType(true), true, false]]
			: [];
		$require = $include->type === Include_::TYPE_REQUIRE || $include->type === Include_::TYPE_REQUIRE_ONCE;
		if ($targets === null || ($targets === [] && !$require)) {
			return $unresolved;
		}

		if ($targets === []) {
			return [];
		}

		$perTarget = [];
		foreach ($targets as $target) {
			$runs = $this->runs->of($include, $target, $scope);
			if ($runs === IncludeRuns::Unfollowed) {
				continue;
			}

			$result = $runs !== IncludeRuns::NoOp ? $this->contexts->after($include, $target, $scope) : null;
			$exit = $result !== null ? $result['exit'] : [];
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

		// An include of a path naming a file that does not exist changes nothing there.
		if (
			$perTarget !== []
			&& !$require
			&& $this->pathResolver->missing($include->expr, $scope->getFile(), $scope) !== []
		) {
			$perTarget[] = $unresolved;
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

				$flag = OnceFlags::fileOf($name);
				if ($flag !== null) {
					// A target another path of the site includes may not have run here.
					$merged[$name] = [TypeCombinator::union(
						$scope->getType(OnceFlags::expression($flag)),
						$type,
					), true, false];

					continue;
				}

				$before = !$scope->hasVariableType($name)->no() ? $scope->getVariableType($name) : $type;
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
