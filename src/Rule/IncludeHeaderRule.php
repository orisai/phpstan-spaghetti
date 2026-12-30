<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Rule;

use OriPhpstan\Spaghetti\Includes\IncludePathResolver;
use OriPhpstan\Spaghetti\Includes\SiteFile;
use OriPhpstan\Spaghetti\Seam\SentText;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use OriPhpstan\Spaghetti\Summary\SummaryValueExtension;
use OriPhpstan\Spaghetti\Summary\TypeDescriptions;
use OriPhpstan\Spaghetti\Typing\DefinedGlobals;
use OriPhpstan\Spaghetti\Typing\IncludeContexts;
use OriPhpstan\Spaghetti\Typing\IncludeRuns;
use OriPhpstan\Spaghetti\Typing\OnceFlags;
use PhpParser\Node;
use PhpParser\Node\Expr\Include_;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\TrinaryLogic;
use PHPStan\Type\MixedType;
use PHPStan\Type\VerbosityLevel;
use function in_array;
use function sprintf;
use function strlen;
use function strpos;
use function substr;

/**
 * @implements Rule<Include_>
 */
final class IncludeHeaderRule implements Rule
{

	private const DeclaredTip = 'The header of the included file declares it.';

	private const GlobalTip = ' A function called before may define it as a global (global $%s), which is not followed.';

	private SummaryStore $store;

	private TypeDescriptions $descriptions;

	private IncludePathResolver $pathResolver;

	private IncludeRuns $runs;

	private IncludeContexts $contexts;

	private string $currentWorkingDirectory;

	private SiteFile $siteFile;

	private DefinedGlobals $definedGlobals;

	public function __construct(
		SummaryStore $store,
		TypeDescriptions $descriptions,
		IncludePathResolver $pathResolver,
		IncludeRuns $runs,
		IncludeContexts $contexts,
		string $currentWorkingDirectory,
		SiteFile $siteFile,
		DefinedGlobals $definedGlobals
	)
	{
		$this->definedGlobals = $definedGlobals;
		$this->siteFile = $siteFile;
		$this->contexts = $contexts;
		$this->store = $store;
		$this->descriptions = $descriptions;
		$this->pathResolver = $pathResolver;
		$this->runs = $runs;
		$this->currentWorkingDirectory = $currentWorkingDirectory;
	}

	public function getNodeType(): string
	{
		return Include_::class;
	}

	/**
	 * @param Scope&DependencyTracker $scope
	 */
	public function processNode(Node $node, Scope $scope): array
	{
		$targets = $this->pathResolver->resolve($node->expr, $this->siteFile->of($scope), $scope);
		if ($targets === null || $targets === []) {
			return [];
		}

		$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::GraphKey);
		$errors = [];
		foreach ($targets as $target) {
			$runs = $this->runs->of($node, $target, $scope);
			if ($runs === IncludeRuns::NoOp) {
				continue;
			}

			$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::headerKey($target));
			$contract = $this->store->contractOf($target);
			if ($contract === null) {
				continue;
			}

			if ($runs !== IncludeRuns::Unfollowed) {
				foreach ($this->requirementErrors($node, $target, $contract[0], $scope) as $error) {
					$errors[] = $error;
				}
			}

			foreach ($contract[0] as $name => [$description]) {
				$certainty = $this->certainty($scope, $name);
				$optional = in_array($name, $contract[2], true);
				if ($optional && $certainty->no()) {
					continue;
				}

				if ($certainty->no()) {
					$byName = OnceFlags::mayBeDefinedByName($scope, $this->store->getOnceTargets(), $name);
					$asGlobal = !$byName && $this->definedGlobals->mayDefineBefore($node, $name, $scope);
					$errors[] = $this->undefinedError($name, $byName || $asGlobal, $target, $asGlobal);

					continue;
				}

				if ($certainty->maybe() && !$optional) {
					$errors[] = $this->undefinedError($name, true, $target, false);
				}

				$declared = $this->descriptions->resolve($description);
				$given = $scope->getVariableType($name);
				if (
					$declared->isSuperTypeOf($given)->yes()
					// A possibly undefined variable at the top level is mixed, whatever it holds where it is defined.
					|| ($certainty->maybe() && $given->isSuperTypeOf(new MixedType())->yes())
				) {
					continue;
				}

				$verbosity = VerbosityLevel::getRecommendedLevelByType($declared, $given);
				$errors[] = Findings::message(sprintf(
					'Variable $%s of included file %s expects %s, %s given.',
					$name,
					$this->relative($target),
					$declared->describe($verbosity),
					$given->describe($verbosity),
				))
					->identifier('orisai.spaghetti.includedVariableType')
					->tip(self::DeclaredTip)
					->build();
			}
		}

		return $errors;
	}

	/**
	 * What the included file requires and this site does not certainly define, unless the including file requires it from
	 * its own includers, which are reported instead.
	 *
	 * @param array<string, mixed> $declared
	 * @param Scope&DependencyTracker $scope
	 * @return list<IdentifierRuleError>
	 */
	private function requirementErrors(
		Include_ $node,
		string $target,
		array $declared,
		Scope $scope
	): array
	{
		$result = $this->contexts->after($node, $target, $scope);
		if ($result === null || $result['requires'] === []) {
			return [];
		}

		$includer = $scope->getFunction() === null && !$scope->isInAnonymousFunction()
			? $this->store->get($this->siteFile->of($scope))
			: null;
		if ($includer !== null && !$includer->included) {
			$includer = null;
		}

		$errors = [];
		foreach ($result['requires'] as $name => [$certain, $file]) {
			$certainty = $this->certainty($scope, $name);
			$certain = $certain && !OnceFlags::mayBeDefinedByName($scope, $this->store->getOnceTargets(), $name);
			if (
				isset($declared[$name])
				|| $certainty->yes()
				|| ($includer !== null && isset($includer->requires[$name]))
			) {
				continue;
			}

			$asGlobal = $certain && (
				$this->definedGlobals->mayDefineBefore($node, $name, $scope)
				|| $this->definedGlobals->mayDefineBeforeReads($target, $name, $scope)
			);
			$certain = $certain && !$asGlobal;
			$errors[] = Findings::message(sprintf(
				'Included file %s reads $%s, which %s here.',
				$this->relative($target),
				$name,
				$certain ? 'is not defined' : 'might not be defined',
			))
				->identifier(
					$certain ? 'orisai.spaghetti.includedVariableUndefined' : 'orisai.spaghetti.includedVariablePossiblyUndefined',
				)
				->tip(SentText::readable(
					sprintf('It is read in %s.', $this->relative($file)) . ($asGlobal ? sprintf(
						self::GlobalTip,
						$name,
					) : ''),
				))
				->build();
		}

		return $errors;
	}

	private function certainty(Scope $scope, string $name): TrinaryLogic
	{
		return $name === 'this' && $scope->isInClass()
			? $scope->hasVariableType($name)
			: OnceFlags::certaintyOf($scope, $this->store->getOnceTargets(), $name);
	}

	private function undefinedError(
		string $name,
		bool $possibly,
		string $target,
		bool $asGlobal
	): IdentifierRuleError
	{
		return Findings::message(sprintf(
			'Variable $%s of included file %s %s.',
			$name,
			$this->relative($target),
			$possibly ? 'might not be defined' : 'is not defined',
		))
			->identifier(
				$possibly ? 'orisai.spaghetti.includedVariablePossiblyUndefined' : 'orisai.spaghetti.includedVariableUndefined',
			)
			->tip(SentText::readable(self::DeclaredTip . ($asGlobal ? sprintf(self::GlobalTip, $name) : '')))
			->build();
	}

	private function relative(string $file): string
	{
		$base = $this->currentWorkingDirectory . '/';

		return strpos($file, $base) === 0 ? substr($file, strlen($base)) : $file;
	}

}
