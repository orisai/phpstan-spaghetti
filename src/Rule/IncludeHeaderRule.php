<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Rule;

use OriPhpstan\Spaghetti\Includes\IncludePathResolver;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use OriPhpstan\Spaghetti\Summary\SummaryValueExtension;
use OriPhpstan\Spaghetti\Summary\TypeDescriptions;
use OriPhpstan\Spaghetti\Typing\IncludeRuns;
use PhpParser\Node;
use PhpParser\Node\Expr\Include_;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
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

	private SummaryStore $store;

	private TypeDescriptions $descriptions;

	private IncludePathResolver $pathResolver;

	private IncludeRuns $runs;

	private string $currentWorkingDirectory;

	public function __construct(
		SummaryStore $store,
		TypeDescriptions $descriptions,
		IncludePathResolver $pathResolver,
		IncludeRuns $runs,
		string $currentWorkingDirectory
	)
	{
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
		$targets = $this->pathResolver->resolve($node->expr, $scope->getFile(), $scope);
		if ($targets === null || $targets === []) {
			return [];
		}

		$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::GraphKey);
		$errors = [];
		foreach ($targets as $target) {
			if ($this->runs->of($node, $target, $scope) === IncludeRuns::NoOp) {
				continue;
			}

			$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::headerKey($target));
			$summary = $this->store->get($target);
			if ($summary === null) {
				continue;
			}

			foreach ($summary->header as $name => [$description, $line, $read]) {
				if (!$read) {
					continue;
				}

				$certainty = self::certainty($scope, $name);
				if ($certainty->no()) {
					$errors[] = $this->undefinedError($name, false, $target, $line);

					continue;
				}

				if ($certainty->maybe()) {
					$errors[] = $this->undefinedError($name, true, $target, $line);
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
				$errors[] = RuleErrorBuilder::message(sprintf(
					'Variable $%s of included file %s expects %s, %s given.',
					$name,
					$this->relative($target),
					$declared->describe($verbosity),
					$given->describe($verbosity),
				))
					->identifier('orisai.spaghetti.includedVariableType')
					->tip(sprintf('The header of the included file declares it on line %d.', $line))
					->build();
			}
		}

		return $errors;
	}

	private static function certainty(Scope $scope, string $name): TrinaryLogic
	{
		// After an include any variable may exist for PHPStan; only the variables the scope knows count.
		if (in_array($name, $scope->getDefinedVariables(), true)) {
			return TrinaryLogic::createYes();
		}

		if (in_array($name, $scope->getMaybeDefinedVariables(), true)) {
			return TrinaryLogic::createMaybe();
		}

		return $name === 'this' && $scope->isInClass()
			? $scope->hasVariableType($name)
			: TrinaryLogic::createNo();
	}

	private function undefinedError(string $name, bool $possibly, string $target, int $line): IdentifierRuleError
	{
		return RuleErrorBuilder::message(sprintf(
			'Variable $%s of included file %s %s.',
			$name,
			$this->relative($target),
			$possibly ? 'might not be defined' : 'is not defined',
		))
			->identifier(
				$possibly ? 'orisai.spaghetti.includedVariablePossiblyUndefined' : 'orisai.spaghetti.includedVariableUndefined',
			)
			->tip(sprintf('The header of the included file declares it on line %d.', $line))
			->build();
	}

	private function relative(string $file): string
	{
		$base = $this->currentWorkingDirectory . '/';

		return strpos($file, $base) === 0 ? substr($file, strlen($base)) : $file;
	}

}
