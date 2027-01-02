<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Typing;

use OriPhpstan\Spaghetti\Includes\IncludePathResolver;
use OriPhpstan\Spaghetti\Includes\OutsideFiles;
use OriPhpstan\Spaghetti\Includes\SiteFile;
use OriPhpstan\Spaghetti\Summary\ScopeVariables;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use OriPhpstan\Spaghetti\Summary\SummaryValueExtension;
use OriPhpstan\Spaghetti\Summary\TypeDescriptions;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\Include_;
use PhpParser\Node\Expr\Variable;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\Scope;
use PHPStan\Analyser\SpecifiedTypes;
use PHPStan\Analyser\TypeSpecifier;
use PHPStan\Analyser\TypeSpecifierContext;
use PHPStan\Node\IssetExpr;
use PHPStan\Type\Constant\ConstantBooleanType;
use PHPStan\Type\Constant\ConstantStringType;
use PHPStan\Type\MixedType;
use PHPStan\Type\NeverType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\TypeUtils;
use function array_fill_keys;
use function array_keys;
use function count;
use function implode;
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

	private WrittenNames $writtenNames;

	private SiteFile $siteFile;

	public function __construct(
		SummaryStore $store,
		TypeDescriptions $descriptions,
		IncludePathResolver $pathResolver,
		IncludeRuns $runs,
		TypeSpecifier $typeSpecifier,
		IncludeContexts $contexts,
		WrittenNames $writtenNames,
		SiteFile $siteFile
	)
	{
		$this->siteFile = $siteFile;
		$this->writtenNames = $writtenNames;
		$this->contexts = $contexts;
		$this->typeSpecifier = $typeSpecifier;
		$this->store = $store;
		$this->descriptions = $descriptions;
		$this->pathResolver = $pathResolver;
		$this->runs = $runs;
	}

	/**
	 * The variables a marker assigns and removes.
	 *
	 * @param Scope&DependencyTracker $scope
	 * @return SpecifiedTypes|null null for a marker without effects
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
		foreach (ScopeVariables::names($variables) as $name) {
			[$type, $isCertain, $mayUnset] = $variables[$name];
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

		return $sure !== [] || $sureNot !== []
			? (new SpecifiedTypes($sure, $sureNot))->setAlwaysOverwriteTypes()
			: null;
	}

	/**
	 * After a statement that may define variables by name: the flag holds the names it may have defined that the scope
	 * does not know, true for any.
	 *
	 * @param list<array{Expr, CallLike|null, int, bool}> $writes each write (ByNameWrites) and whether its names are known
	 *     where the marker stands
	 * @param Scope&DependencyTracker $scope
	 */
	public function named(array $writes, Scope $scope): ?SpecifiedTypes
	{
		$onceTargets = $this->store->getOnceTargets();
		$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::GraphKey);
		if (!in_array(OnceFlags::Unresolved, $onceTargets, true)) {
			return null;
		}

		$known = [...$scope->getDefinedVariables(), ...$scope->getMaybeDefinedVariables()];
		$types = [];
		foreach ($writes as [$write, $call, $argument, $settled]) {
			$names = null;
			if ($write instanceof Include_) {
				$names = [];
				$exit = $this->exitVariables($write, $scope);
				foreach (ScopeVariables::names($exit) as $name) {
					$type = $exit[$name][0];
					if ($name === OnceFlags::variableName(OnceFlags::Unresolved) && $type !== null) {
						$types[] = $type;
					} elseif ($type !== null && OnceFlags::fileOf($name) === null) {
						$names[] = $name;
					}
				}
			} elseif ($settled) {
				$names = $this->writtenNames->of($write, $call, $argument, $scope);
			}

			if ($names === null) {
				return $this->flags([OnceFlags::Unresolved => true], $scope);
			}

			foreach ($names as $name) {
				if (!in_array($name, $known, true)) {
					$types[] = new ConstantStringType($name);
				}
			}
		}

		if ($types === []) {
			return null;
		}

		$before = $scope->getType(OnceFlags::expression(OnceFlags::Unresolved));

		return $this->flag(OnceFlags::Unresolved, TypeCombinator::union($before, ...$types), $scope);
	}

	/**
	 * @param array<string, bool> $flags
	 * @param Scope&DependencyTracker $scope
	 */
	public function flags(array $flags, Scope $scope): ?SpecifiedTypes
	{
		$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::GraphKey);
		$specified = null;
		foreach ($flags as $flag => $value) {
			if (in_array($flag, $this->store->getOnceTargets(), true)) {
				$types = $this->flag($flag, new ConstantBooleanType($value), $scope);
				$specified = $specified !== null ? $specified->unionWith($types)->setAlwaysOverwriteTypes() : $types;
			}
		}

		return $specified;
	}

	private function flag(string $flag, Type $type, Scope $scope): SpecifiedTypes
	{
		return $this->typeSpecifier
			->create(OnceFlags::expression($flag), $type, TypeSpecifierContext::createTrue(), $scope)
			->setAlwaysOverwriteTypes();
	}

	/**
	 * The markers of the optional inputs of an included file that keep the value they entered it with.
	 *
	 * @param Scope&DependencyTracker $scope
	 */
	public function entered(Scope $scope): ?SpecifiedTypes
	{
		$sure = [];
		foreach ($this->optionalInputs($scope) as $name => $declared) {
			$entered = $this->typeSpecifier->create(
				OptionalDefaults::entered($name),
				$declared,
				TypeSpecifierContext::createTrue(),
				$scope,
			);
			foreach ($entered->getSureTypes() as $key => $sureType) {
				$sure[$key] = $sureType;
			}
		}

		return $sure !== [] ? (new SpecifiedTypes($sure, []))->setAlwaysOverwriteTypes() : null;
	}

	/**
	 * After a top-level statement naming optional inputs: an input it left certainly defined for the first time, which
	 * PHPStan reads as mixed, has the declared type it kept (without null or the falsy values) joined with its defaults.
	 *
	 * @param array<string, array{list<Expr>, bool, bool}> $defaults
	 * @param Scope&DependencyTracker $scope
	 */
	public function defaulted(array $defaults, Scope $scope): ?SpecifiedTypes
	{
		$file = $this->siteFile->of($scope);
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
	 * What the headers of the files an include may run say they throw, as a PHPDoc type; null where one says nothing.
	 *
	 * @param Scope&DependencyTracker $scope
	 */
	public function includeThrows(Include_ $include, Scope $scope): ?string
	{
		$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::GraphKey);
		$targets = $this->pathResolver->resolve($include->expr, $this->siteFile->of($scope), $scope);
		$thrown = null;
		foreach ($targets ?? [] as $target) {
			if ($this->runs->of($include, $target, $scope) === IncludeRuns::NoOp) {
				continue;
			}

			$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::headerKey($target));
			$throws = $this->store->signatureOf($target)['throws'] ?? null;
			if ($throws === null) {
				return null;
			}

			$thrown ??= [];
			foreach (TypeUtils::flattenTypes($this->descriptions->resolve($throws[0])) as $type) {
				if (!$type->isVoid()->yes()) {
					$thrown['\\' . implode('&\\', $type->getObjectClassNames())] = true;
				}
			}
		}

		return $thrown === null ? null : ($thrown === [] ? 'void' : implode('|', array_keys($thrown)));
	}

	/**
	 * The variables, `this` too, whose objects an include may change without assigning the variable: those the file hands
	 * to other code, of a file described by its header all the header names.
	 *
	 * @param Scope&DependencyTracker $scope
	 * @return list<string>
	 */
	public function touched(Include_ $include, Scope $scope): array
	{
		$touched = [];
		foreach ($this->pathResolver->resolve($include->expr, $this->siteFile->of($scope), $scope) ?? [] as $target) {
			$runs = $this->runs->of($include, $target, $scope);
			if ($runs === IncludeRuns::NoOp || $runs === IncludeRuns::Unfollowed) {
				continue;
			}

			$result = $this->contexts->after($include, $target, $scope);
			$touched += array_fill_keys($result['touched'] ?? [], true);
			$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::headerKey($target));
			$foreign = $this->store->foreign($target);
			if ($foreign !== null && $foreign['notFollowed'] === OutsideFiles::Header) {
				$touched += $foreign['header'] + array_fill_keys($foreign['optional'], true) + ['this' => true];
			}
		}

		$names = [];
		foreach (ScopeVariables::names($touched) as $name) {
			$known = $name === 'this' ? $scope->isInClass() : !$scope->hasVariableType($name)->no();
			if ($known && !$scope->getVariableType($name)->isObject()->no()) {
				$names[] = $name;
			}
		}

		return $names;
	}

	/**
	 * What an include writes of a file's outputs.
	 *
	 * @param list<string> $names
	 * @param Scope&DependencyTracker $scope
	 * @return array<string, array{bool, Type|null, list<string>|null, bool}> per name whether every target writes it on
	 *     every path back to the includer, the type the targets leave it with, the targets that may write it (null: an
	 *     include the package cannot follow, which may write each of them with anything), and whether every such write is
	 *     known
	 */
	public function includeWrites(Include_ $include, array $names, Scope $scope): array
	{
		if ($this->store->isBuilding() || $scope->getFunction() !== null || $scope->isInAnonymousFunction()) {
			return [];
		}

		$file = $this->siteFile->of($scope);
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
				$writes[$name] = [false, new MixedType(), null, false];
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
					$known = $certain || $summary->writes !== null;
				} elseif ($foreign !== null && isset($foreign['outputs'][$name])) {
					$certain = true;
					$known = true;
				} elseif (isset($foreign['overwrites'][$name])) {
					[$certain, $assigns] = $foreign['overwrites'][$name];
					$perTarget[$name][$target] = [
						$certain && $runs === IncludeRuns::Runs,
						$assigns ? new MixedType(true) : null,
						true,
					];

					continue;
				} else {
					continue;
				}

				$left = $exit[$name] ?? null;
				$perTarget[$name][$target] = [
					$certain && $runs === IncludeRuns::Runs,
					$left !== null ? $this->descriptions->resolve($left[0]) : null,
					$known,
				];
			}
		}

		$writes = [];
		foreach ($perTarget as $name => $byTarget) {
			$certain = $everyPath && count($byTarget) === count($targets);
			$known = true;
			$type = null;
			foreach ($byTarget as [$targetCertain, $targetType, $targetKnown]) {
				$certain = $certain && $targetCertain;
				$known = $known && $targetKnown;
				if ($targetType !== null) {
					$type = $type !== null ? TypeCombinator::union($type, $targetType) : $targetType;
				}
			}

			$writes[$name] = [$certain, $type, array_keys($byTarget), $known];
		}

		return $writes;
	}

	/**
	 * @param Scope&DependencyTracker $scope
	 * @return array<string, Effect>
	 */
	private function entryVariables(Scope $scope): array
	{
		$file = $this->siteFile->of($scope);
		$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::entryKey($file));
		$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::GraphKey);
		$summary = $this->store->get($file);
		$variables = [];
		if ($summary === null || !$summary->included) {
			foreach ($this->store->flagsOf($file) as $flag) {
				$variables[OnceFlags::variableName($flag)] = [
					new ConstantBooleanType(in_array($flag, OnceFlags::argumentFlags(), true)),
					true,
					false,
				];
			}

			return $variables;
		}

		foreach ($summary->entry as $name => [$description, $certain]) {
			$variables[$name] = [$this->descriptions->resolve($description), $certain, false];
		}

		// An optional input is possibly defined, with the declared type, whatever the include sites pass.
		foreach ($this->optionalInputs($scope) as $name => $declared) {
			$variables[$name] = [$declared, false, false];
		}

		return $variables;
	}

	/**
	 * @param Scope&DependencyTracker $scope
	 * @return array<string, Type> the declared types of the optional inputs of an included file
	 */
	private function optionalInputs(Scope $scope): array
	{
		$file = $this->siteFile->of($scope);
		$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::entryKey($file));
		$summary = $this->store->get($file);
		if ($summary === null || !$summary->included) {
			return [];
		}

		$inputs = [];
		foreach ($summary->optional as $name) {
			$inputs[$name] = $this->descriptions->resolve($summary->header[$name][0]);
		}

		return $inputs;
	}

	/**
	 * @param Scope&DependencyTracker $scope
	 * @return array<string, Effect>
	 */
	private function exitVariables(Include_ $include, Scope $scope): array
	{
		$targets = $this->pathResolver->resolve($include->expr, $this->siteFile->of($scope), $scope);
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
				foreach (ScopeVariables::names($exit ?? []) as $name) {
					$variable = $exit[$name] ?? null;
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

			if ($runs !== IncludeRuns::NoOp) {
				$targetVariables = $this->overwritten(
					$include,
					$target,
					$runs === IncludeRuns::Runs,
				) + $targetVariables;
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
			&& $this->pathResolver->missing($include->expr, $this->siteFile->of($scope), $scope) !== []
		) {
			$perTarget[] = $unresolved;
		}

		return $this->mergeTargets($perTarget, $scope);
	}

	/**
	 * The variables a file writes though their types are not known (SummaryStore::overwritesOf()).
	 *
	 * @return array<string, Effect>
	 */
	private function overwritten(Include_ $include, string $target, bool $runs): array
	{
		$variables = [];
		foreach (ScopeVariables::names($this->store->overwritesOf($target)) as $name) {
			[$certain, $assigns, $unsets] = $this->store->overwritesOf($target)[$name];
			if ($name === $include->getAttribute(SeedVisitor::AssignedAttribute)) {
				continue;
			}

			$certain = $certain && $runs;
			$variables[$name] = !$assigns || ($unsets && !$runs) ? [null, $certain && !$assigns, false] : [new MixedType(
				true,
			), $certain || $unsets, $unsets];
		}

		return $variables;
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
			foreach (ScopeVariables::names($merged) as $name) {
				$type = $merged[$name][0];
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
