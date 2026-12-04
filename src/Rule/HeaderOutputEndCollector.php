<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Rule;

use OriPhpstan\Spaghetti\Seam\Effects\FileFlow;
use OriPhpstan\Spaghetti\Seam\Effects\OutputFlows;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use OriPhpstan\Spaghetti\Summary\SummaryValueExtension;
use OriPhpstan\Spaghetti\Summary\TypeDescriptions;
use OriPhpstan\Spaghetti\Typing\IncludeEnds;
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
use PHPStan\Node\UnreachableStatementNode;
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
 * HeaderOutputEndRule. A throw statement or expression at the top level is a stopping point too. The writes come from
 * the tracing core's control flow of the top level, fed by this walk (its calls, PHPStan's write-backs) and told what
 * each include writes, and asked once the walk has fed the whole top level: PHPStan's types are taken at each stopping
 * point, the findings of the file are collected where the walk ends (the end marker, or the unreachable statements
 * that hold it).
 *
 * @phpstan-type Finding array{string, string, string, int, string, string|null, int, string, string, string, list<int>|null, string|null, list<array{int, int}>}
 *
 * @implements Collector<Node, list<list<Finding>>>
 */
final class HeaderOutputEndCollector implements Collector
{

	private SummaryStore $store;

	private TypeDescriptions $descriptions;

	private RuleLevelHelper $ruleLevelHelper;

	private OutputFlows $flows;

	private SeedEffects $effects;

	private IncludeEnds $includeEnds;

	private ?string $file = null;

	/** @var list<array{Node, bool, list<Finding>}> */
	private array $stops = [];

	public function __construct(
		SummaryStore $store,
		TypeDescriptions $descriptions,
		RuleLevelHelper $ruleLevelHelper,
		OutputFlows $flows,
		SeedEffects $effects,
		IncludeEnds $includeEnds
	)
	{
		$this->includeEnds = $includeEnds;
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
	 * @return list<list<Finding>>|null
	 */
	public function processNode(Node $node, Scope $scope): ?array
	{
		// Every node of the top level: its calls, conditions, loops and PHPStan's write-backs.
		$flow = $this->flows->of($scope->getFile());
		if ($flow !== null && $scope->getFunction() === null && !$scope->isInAnonymousFunction()) {
			$this->flows->feed($flow, $node, $scope);
			if ($node instanceof Include_) {
				$ends = $this->includeEnds->of($node, $scope);
				if ($ends !== null) {
					$flow->assumeTerminating($node, $ends);
				}
			}
		}

		if ($node instanceof Expr\Throw_) {
			return $this->stop($node, $scope);
		}

		if (!$node instanceof Stmt) {
			return null;
		}

		if ($node instanceof SeedStatement && $node->seed === Seed::Enter) {
			$flow = $node->getAttribute(FileFlow::Attribute);
			if ($flow instanceof FileFlow && $flow->hasOutputs()) {
				$this->flows->enter($scope->getFile(), $flow);
				$this->file = $scope->getFile();
				$this->stops = [];
			}

			return null;
		}

		if ($node instanceof SeedStatement && $node->seed === Seed::Leave) {
			$this->assumeInclude($node, $scope);

			return null;
		}

		// @phpstan-ignore phpstanApi.instanceofAssumption (where the walk ends when the end marker is not reached)
		if ($node instanceof UnreachableStatementNode) {
			return self::holdsTheEnd($node) ? $this->complete($scope->getFile()) : null;
		}

		$stops = $this->stop($node, $scope);

		return $node instanceof SeedStatement && $node->seed === Seed::End
			? $this->complete($scope->getFile()) ?? $stops
			: $stops;
	}

	private static function holdsTheEnd(UnreachableStatementNode $node): bool
	{
		foreach ([$node->getOriginalStatement(), ...$node->getNextStatements()] as $stmt) {
			if ($stmt instanceof SeedStatement && $stmt->seed === Seed::End) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The walk has fed the whole top level: the writes that reach each stopping point met.
	 *
	 * @return list<list<Finding>>|null
	 */
	private function complete(string $file): ?array
	{
		$flow = $this->flows->of($file);
		if ($flow === null || $this->file !== $file) {
			return null;
		}

		$this->flows->complete($flow);
		$stops = [];
		foreach ($this->stops as [$node, $atEnd, $findings]) {
			// A wrong type where the file can never stop is no finding.
			if ($flow->neverRuns($atEnd ? null : $node)) {
				continue;
			}

			foreach ($findings as $i => $finding) {
				if ($finding[0] !== 'orisai.spaghetti.headerOutputType') {
					continue;
				}

				$positions = [];
				$bindings = [];
				$reaching = $atEnd
					? $flow->reachingAtEnd($finding[4])
					: $flow->reaching($node, $finding[4]);
				foreach ($reaching ?? [] as [$at, $line, $binding]) {
					$positions[] = $at;
					if ($binding) {
						$bindings[] = [$line, $at];
					}
				}

				$findings[$i][10] = $reaching !== null ? $positions : null;
				$findings[$i][12] = $bindings;
			}

			$stops[] = $findings;
		}

		$this->stops = [];

		return $stops === [] ? null : $stops;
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
	 * What is wrong at a stopping point by PHPStan's scope there; the writes that reach it once the walk is complete
	 * (where the file has no flow, at once: the writes before it in the source).
	 *
	 * @param Scope&DependencyTracker $scope
	 * @return list<list<Finding>>|null
	 */
	private function stop(Node $node, Scope $scope): ?array
	{
		$atEnd = $node instanceof SeedStatement && $node->seed === Seed::End;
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
				null,
				$thrown,
				[],
			];
		}

		if ($errors === []) {
			return null;
		}

		if ($this->flows->of($file) === null || $this->file !== $file) {
			return [$errors];
		}

		$this->stops[] = [$node, $atEnd, $errors];

		return null;
	}

}
