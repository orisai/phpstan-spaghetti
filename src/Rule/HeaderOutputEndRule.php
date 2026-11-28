<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Rule;

use OriPhpstan\Spaghetti\Summary\SummaryStore;
use OriPhpstan\Spaghetti\Summary\SummaryValueExtension;
use OriPhpstan\Spaghetti\Summary\TypeDescriptions;
use OriPhpstan\Spaghetti\Typing\Seed;
use OriPhpstan\Spaghetti\Typing\SeedStatement;
use PhpParser\Node;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Stmt;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Rules\RuleLevelHelper;
use PHPStan\Type\ErrorType;
use PHPStan\Type\MixedType;
use PHPStan\Type\Type;
use PHPStan\Type\VerbosityLevel;
use function in_array;
use function sprintf;

/**
 * Where an included file returns to its includer (a top-level return, its end), each output its header declares must
 * be defined with the declared type, as PHPStan checks a @param-out parameter where a function returns.
 *
 * @implements Rule<Stmt>
 */
final class HeaderOutputEndRule implements Rule
{

	public const MetadataKey = 'orisai.spaghetti.headerOutput';

	private SummaryStore $store;

	private TypeDescriptions $descriptions;

	private RuleLevelHelper $ruleLevelHelper;

	public function __construct(SummaryStore $store, TypeDescriptions $descriptions, RuleLevelHelper $ruleLevelHelper)
	{
		$this->store = $store;
		$this->descriptions = $descriptions;
		$this->ruleLevelHelper = $ruleLevelHelper;
	}

	public function getNodeType(): string
	{
		return Stmt::class;
	}

	/**
	 * @param Scope&DependencyTracker $scope
	 */
	public function processNode(Node $node, Scope $scope): array
	{
		$atEnd = $node instanceof SeedStatement && $node->seed === Seed::End;
		if (
			(!$atEnd && !$node instanceof Stmt\Return_)
			|| $scope->getFunction() !== null
			|| $scope->isInAnonymousFunction()
		) {
			return [];
		}

		$file = $scope->getFile();
		$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::headerKey($file));
		$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::entryKey($file));
		$summary = $this->store->get($file);
		if ($summary === null || !$summary->included || $summary->outputs === []) {
			return [];
		}

		$where = $atEnd ? 'at the end of the file' : 'when the file returns';
		$errors = [];
		foreach ($summary->outputs as $name => [$description, $line]) {
			$tip = sprintf(
				'The header declares it on line %d; the include sites continue with the declared type.',
				$line,
			);
			if (in_array($name, $scope->getDefinedVariables(), true)) {
				$certain = true;
			} elseif (in_array($name, $scope->getMaybeDefinedVariables(), true)) {
				$certain = false;
			} else {
				$errors[] = $this->error(
					sprintf('Variable $%s declared as output by the file header is not defined %s.', $name, $where),
					'orisai.spaghetti.headerOutputUndefined',
					$tip,
					$node,
					$atEnd,
				);

				continue;
			}

			if (!$certain) {
				$errors[] = $this->error(
					sprintf(
						'Variable $%s declared as output by the file header might not be defined %s.',
						$name,
						$where,
					),
					'orisai.spaghetti.headerOutputPossiblyUndefined',
					$tip,
					$node,
					$atEnd,
				);
			}

			$declared = $this->descriptions->resolve($description);
			$variable = new Variable($name);
			$found = $this->ruleLevelHelper->findTypeToCheck(
				$scope,
				$variable,
				'',
				static fn (Type $type): bool => $declared->isSuperTypeOf($type)->yes(),
			);
			$given = $scope->getType($variable);
			if (
				$found->getType() instanceof ErrorType
				|| $declared->isSuperTypeOf($given)->yes()
				// A possibly undefined variable at the top level is mixed, whatever it holds where it is defined.
				|| (!$certain && $given->isSuperTypeOf(new MixedType())->yes())
			) {
				continue;
			}

			$verbosity = VerbosityLevel::getRecommendedLevelByType($declared, $given);
			$errors[] = $this->error(
				sprintf(
					'Variable $%s declared as output by the file header expects %s, %s given %s.',
					$name,
					$declared->describe($verbosity),
					$given->describe($verbosity),
					$where,
				),
				'orisai.spaghetti.headerOutputType',
				$tip,
				$node,
				$atEnd,
			);
		}

		return $errors;
	}

	private function error(
		string $message,
		string $identifier,
		string $tip,
		Node $node,
		bool $atEnd
	): IdentifierRuleError
	{
		$builder = RuleErrorBuilder::message($message)
			->identifier($identifier)
			->tip($tip)
			->line($node->getStartLine());
		if ($atEnd) {
			// The end is a marker, whose errors are dropped otherwise.
			$builder->metadata([self::MetadataKey => true]);
		}

		return $builder->build();
	}

}
