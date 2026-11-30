<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Rule;

use OriPhpstan\Spaghetti\Seam\Effects\FileFlow;
use OriPhpstan\Spaghetti\Seam\Effects\OutputFlows;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use OriPhpstan\Spaghetti\Summary\SummaryValueExtension;
use OriPhpstan\Spaghetti\Summary\TypeDescriptions;
use OriPhpstan\Spaghetti\Typing\OnceFlags;
use OriPhpstan\Spaghetti\Typing\Seed;
use OriPhpstan\Spaghetti\Typing\SeedEffects;
use OriPhpstan\Spaghetti\Typing\SeedStatement;
use OriPhpstan\Spaghetti\Typing\SeedVisitor;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Include_;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Stmt;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;
use PHPStan\Rules\RuleLevelHelper;
use PHPStan\Type\ErrorType;
use PHPStan\Type\MixedType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\VerbosityLevel;
use function array_keys;
use function in_array;
use function sprintf;
use const PHP_INT_MAX;

/**
 * Where an included file returns to its includer (a top-level return, its end), each output its header declares must
 * be defined with the declared type, as PHPStan checks a @param-out parameter where a function returns; what is wrong
 * there, with the part of the type the declaration does not accept and the writes that may give it, for
 * HeaderOutputEndRule. The writes come from the tracing core's control flow of the top level, fed by this walk (its
 * calls) and told what each include writes.
 *
 * @phpstan-type Finding array{string, string, string, int, string, string|null, int, string, string, string, list<int>|null, string|null, list<array{int, int}>}
 *
 * @implements Collector<Node, list<Finding>>
 */
final class HeaderOutputEndCollector implements Collector
{

	private SummaryStore $store;

	private TypeDescriptions $descriptions;

	private RuleLevelHelper $ruleLevelHelper;

	private OutputFlows $flows;

	private SeedEffects $effects;

	public function __construct(
		SummaryStore $store,
		TypeDescriptions $descriptions,
		RuleLevelHelper $ruleLevelHelper,
		OutputFlows $flows,
		SeedEffects $effects
	)
	{
		$this->store = $store;
		$this->descriptions = $descriptions;
		$this->ruleLevelHelper = $ruleLevelHelper;
		$this->flows = $flows;
		$this->effects = $effects;
	}

	public function getNodeType(): string
	{
		return Node::class;
	}

	/**
	 * @param Scope&DependencyTracker $scope
	 * @return list<Finding>|null
	 */
	public function processNode(Node $node, Scope $scope): ?array
	{
		if (!$node instanceof Stmt) {
			// A call and PHPStan's virtual nodes (its write-back of a by-reference argument).
			$flow = $this->flows->of($scope->getFile());
			if (
				$flow !== null
				&& (!$node instanceof Expr || ($node instanceof Expr\CallLike && !$node->isFirstClassCallable()))
				&& $scope->getFunction() === null
				&& !$scope->isInAnonymousFunction()
			) {
				$this->flows->feed($flow, $node, $scope);
			}

			return null;
		}

		if ($node instanceof SeedStatement && $node->seed === Seed::Enter) {
			$flow = $node->getAttribute(FileFlow::Attribute);
			if ($flow instanceof FileFlow && $flow->hasOutputs()) {
				$this->flows->enter($scope->getFile(), $flow);
			}

			return null;
		}

		if ($node instanceof SeedStatement && $node->seed === Seed::Leave) {
			$this->assumeInclude($node, $scope);

			return null;
		}

		return $this->stop($node, $scope);
	}

	/**
	 * What the include writes of each output, as the package follows it.
	 *
	 * @param Scope&DependencyTracker $scope
	 */
	private function assumeInclude(SeedStatement $leave, Scope $scope): void
	{
		$include = $leave->getAttribute(SeedVisitor::IncludeAttribute);
		$flow = $this->flows->of($scope->getFile());
		if (
			!$include instanceof Include_
			|| $flow === null
			|| $scope->getFunction() !== null
			|| $scope->isInAnonymousFunction()
		) {
			return;
		}

		$summary = $this->store->get($scope->getFile());
		if ($summary === null || $summary->outputs === []) {
			return;
		}

		$writes = $this->effects->includeWrites($include, array_keys($summary->outputs), $scope);
		foreach ($summary->outputs as $name => $_) {
			$flow->assumeInclude($include, $name, FileFlow::tier(isset($writes[$name]), $writes[$name][0] ?? false));
		}
	}

	/**
	 * @param Scope&DependencyTracker $scope
	 * @return list<Finding>|null
	 */
	public function stop(Node $node, Scope $scope): ?array
	{
		$atEnd = $node instanceof SeedStatement && $node->seed === Seed::End;
		// A throw statement or expression, through HeaderOutputThrowCollector.
		$throws = $node instanceof Expr\Throw_;
		if (
			(!$atEnd && !$throws && !$node instanceof Stmt\Return_)
			|| $scope->getFunction() !== null
			|| $scope->isInAnonymousFunction()
		) {
			return null;
		}

		$file = $scope->getFile();
		$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::headerKey($file));
		$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::entryKey($file));
		$summary = $this->store->get($file);
		if ($summary === null || !$summary->included || $summary->outputs === []) {
			return null;
		}

		$where = $atEnd ? 'at the end of the file' : ($throws ? 'when the file throws' : 'when the file returns');
		$stop = $atEnd
			? 'at the end of the file'
			: sprintf($throws ? 'at the throw on line %d' : 'at the return on line %d', $node->getStartLine());
		// The end marker stands after the last statement: every write precedes it.
		$position = $atEnd ? PHP_INT_MAX : $node->getStartFilePos();
		$thrown = $node instanceof Expr\Throw_ ? $this->descriptions->describe($scope->getType($node->expr)) : null;
		$flow = $this->flows->of($file);
		$errors = [];
		foreach ($summary->outputs as $name => [$description, $line]) {
			$tip = sprintf(
				'The header declares it on line %d; the include sites continue with the declared type.',
				$line,
			);
			if (in_array($name, $scope->getDefinedVariables(), true)) {
				$certain = true;
			} elseif (
				in_array($name, $scope->getMaybeDefinedVariables(), true)
				|| OnceFlags::mayHaveRunUnresolved($scope, $this->store->getOnceTargets())
			) {
				$certain = false;
			} else {
				$errors[] = [
					'orisai.spaghetti.headerOutputUndefined',
					sprintf('Variable $%s declared as output by the file header is not defined %s.', $name, $where),
					$tip,
					$node->getStartLine(),
					$name,
					null,
					$position,
					$stop,
					$description,
					'',
					null,
					$thrown,
					[],
				];

				continue;
			}

			if (!$certain) {
				$errors[] = [
					'orisai.spaghetti.headerOutputPossiblyUndefined',
					sprintf(
						'Variable $%s declared as output by the file header might not be defined %s.',
						$name,
						$where,
					),
					$tip,
					$node->getStartLine(),
					$name,
					null,
					$position,
					$stop,
					$description,
					'',
					null,
					$thrown,
					[],
				];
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

			$reaching = $flow !== null
				? ($atEnd ? $flow->reachingAtEnd($name) : $flow->reaching($node, $name))
				: null;
			$positions = null;
			$bindings = [];
			if ($reaching !== null) {
				$positions = [];
				foreach ($reaching as [$at, $line, $binding]) {
					$positions[] = $at;
					if ($binding) {
						$bindings[] = [$line, $at];
					}
				}
			}

			$verbosity = VerbosityLevel::getRecommendedLevelByType($declared, $given);
			$errors[] = [
				'orisai.spaghetti.headerOutputType',
				sprintf(
					'Variable $%s declared as output by the file header expects %s, %s given %s.',
					$name,
					$declared->describe($verbosity),
					$given->describe($verbosity),
					$where,
				),
				$tip,
				$node->getStartLine(),
				$name,
				$this->descriptions->describe(TypeCombinator::remove($given, $declared)),
				$position,
				$stop,
				$description,
				$this->descriptions->describe($given),
				$positions,
				$thrown,
				$bindings,
			];
		}

		return $errors === [] ? null : $errors;
	}

}
