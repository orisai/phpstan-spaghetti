<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Rule;

use OriPhpstan\Spaghetti\Includes\SiteFile;
use OriPhpstan\Spaghetti\Seam\Effects\CalledGlobals;
use OriPhpstan\Spaghetti\Seam\Effects\Dependencies;
use OriPhpstan\Spaghetti\Seam\Effects\FileFlow;
use OriPhpstan\Spaghetti\Seam\Effects\OutputFlows;
use OriPhpstan\Spaghetti\Seam\Effects\UnseenCalls;
use OriPhpstan\Spaghetti\Seam\SentText;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use OriPhpstan\Spaghetti\Summary\SummaryValueExtension;
use OriPhpstan\Spaghetti\Summary\TypeDescriptions;
use OriPhpstan\Spaghetti\Typing\DefinedGlobals;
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
use PHPStan\Reflection\ClassReflection;
use PHPStan\Rules\RuleLevelHelper;
use PHPStan\Type\ErrorType;
use PHPStan\Type\MixedType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\VerbosityLevel;
use function array_keys;
use function sprintf;
use const PHP_INT_MAX;

/**
 * What is wrong with each declared output where an included file goes back to its includer (a top-level return or
 * throw, its end), for HeaderOutputEndRule: the part of the type not accepted and the writes that may give it.
 *
 * @phpstan-type Finding array{string, string, string, int, string, string|null, int, string, string, string, list<int>|null, string|null, list<array{int, int}>}
 *
 * @implements Collector<Node, list<list<Finding>>>
 */
final class HeaderOutputEndCollector implements Collector
{

	private const Tip = 'The include sites continue with the declared type.';

	private SummaryStore $store;

	private TypeDescriptions $descriptions;

	private RuleLevelHelper $ruleLevelHelper;

	private OutputFlows $flows;

	private SeedEffects $effects;

	private IncludeEnds $includeEnds;

	private ?string $file = null;

	/** @var list<array{Node, bool, list<Finding>}> */
	private array $stops = [];

	/** @var array<string, list<ClassReflection>> by the place of a method call of the top level, the classes of its object */
	private array $receivers = [];

	private CalledGlobals $calledGlobals;

	private DefinedGlobals $definedGlobals;

	private UnseenCalls $unseenCalls;

	private SiteFile $siteFile;

	public function __construct(
		SummaryStore $store,
		TypeDescriptions $descriptions,
		RuleLevelHelper $ruleLevelHelper,
		OutputFlows $flows,
		SeedEffects $effects,
		IncludeEnds $includeEnds,
		SiteFile $siteFile,
		CalledGlobals $calledGlobals,
		DefinedGlobals $definedGlobals,
		UnseenCalls $unseenCalls
	)
	{
		$this->unseenCalls = $unseenCalls;
		$this->definedGlobals = $definedGlobals;
		$this->calledGlobals = $calledGlobals;
		$this->siteFile = $siteFile;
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
		$stops = $this->stopsAt($node, $scope);

		return $stops === null ? null : SentText::encode($stops);
	}

	/**
	 * @param Scope&DependencyTracker $scope
	 * @return list<list<Finding>>|null
	 */
	private function stopsAt(Node $node, Scope $scope): ?array
	{
		// Every node of the top level: its calls, conditions, loops and PHPStan's write-backs.
		$flow = $this->flows->of($this->siteFile->of($scope));
		if ($flow !== null && $scope->getFunction() === null && !$scope->isInAnonymousFunction()) {
			$this->flows->feed($flow, $node, $scope);
			if ($node instanceof Expr\MethodCall || $node instanceof Expr\NullsafeMethodCall) {
				$this->receivers[self::placeOf($node->var)] = $scope->getType($node->var)->getObjectClassReflections();
			}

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
				$this->flows->enter($this->siteFile->of($scope), $flow);
				$this->file = $this->siteFile->of($scope);
				$this->stops = [];
				$this->receivers = [];
			}

			return null;
		}

		if ($node instanceof SeedStatement && $node->seed === Seed::Leave) {
			$this->assumeInclude($node, $scope);

			return null;
		}

		// @phpstan-ignore phpstanApi.instanceofAssumption (where the walk ends when the end marker is not reached)
		if ($node instanceof UnreachableStatementNode) {
			return self::holdsTheEnd($node) ? $this->complete($this->siteFile->of($scope), $scope) : null;
		}

		$stops = $this->stop($node, $scope);

		return $node instanceof SeedStatement && $node->seed === Seed::End
			? $this->complete($this->siteFile->of($scope), $scope) ?? $stops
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
	 * @param Scope&DependencyTracker $scope
	 * @return list<list<Finding>>|null
	 */
	private function complete(string $file, Scope $scope): ?array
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
				if (
					$finding[0] === 'orisai.spaghetti.headerOutputUndefined'
					&& $this->mayBeDefinedAsGlobal($file, $flow, $atEnd ? null : $node, $finding[4], $scope)
				) {
					$findings[$i][0] = 'orisai.spaghetti.headerOutputPossiblyUndefined';
					$findings[$i][1] = self::possiblyUndefined($finding[4], $finding[7]);
					$findings[$i][2] = self::Tip . DefinedGlobals::tip($finding[4]);

					continue;
				}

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
		$this->receivers = [];

		return $stops === [] ? null : $stops;
	}

	/**
	 * Whether a function called before the stopping point, by the file or before it starts, may define the output as a
	 * global.
	 *
	 * @param Node|null $at null: the end
	 * @param Scope&DependencyTracker $scope
	 */
	private function mayBeDefinedAsGlobal(string $file, FileFlow $flow, ?Node $at, string $name, Scope $scope): bool
	{
		if (!$this->definedGlobals->runsInGlobalScope($file, $scope)) {
			return false;
		}

		$tracked = Dependencies::tracked($scope);
		$names = [];
		$includes = [];
		foreach ($flow->ranBefore($at) as $node) {
			if ($node instanceof Include_) {
				$includes[] = $node->getStartFilePos();

				continue;
			}

			$names += $this->calledGlobals->ofCall(
				$file,
				$node,
				$flow->effects(),
				fn (Expr $object): array => $this->receivers[self::placeOf($object)] ?? [],
				$tracked,
			);
		}

		foreach ($this->unseenCalls->conversionsOf($file, $flow->effects(), $tracked) as $object) {
			if ($flow->mayHaveRun($object, $at)) {
				$names += CalledGlobals::ofConversion();
			}
		}

		return $this->definedGlobals->defines($file, [$names, $includes], $name, $scope)
			|| $this->definedGlobals->mayDefineBeforeEntry($file, $name, $scope);
	}

	private static function placeOf(Node $node): string
	{
		return $node->getStartFilePos() . ':' . $node->getEndFilePos();
	}

	private static function possiblyUndefined(string $name, string $where): string
	{
		return sprintf('Variable $%s declared as output by the file header might not be defined %s.', $name, $where);
	}

	/**
	 * What the include writes of each output, as the package follows it.
	 *
	 * @param Scope&DependencyTracker $scope
	 */
	private function assumeInclude(SeedStatement $leave, Scope $scope): void
	{
		$include = $leave->getAttribute(SeedVisitor::IncludeAttribute);
		$flow = $this->flows->of($this->siteFile->of($scope));
		if (
			!$include instanceof Include_
			|| $flow === null
			|| $scope->getFunction() !== null
			|| $scope->isInAnonymousFunction()
		) {
			return;
		}

		$summary = $this->store->get($this->siteFile->of($scope));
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

		$file = $this->siteFile->of($scope);
		$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::headerKey($file));
		$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::entryKey($file));
		$summary = $this->store->get($file);
		if ($summary === null || !$summary->included || $summary->outputs === []) {
			return null;
		}

		$where = $atEnd ? 'at the end of the file' : ($throws ? 'when the file throws' : 'when the file returns');
		// The end marker stands after the last statement: every write precedes it.
		$position = $atEnd ? PHP_INT_MAX : $node->getStartFilePos();
		$thrown = $node instanceof Expr\Throw_ ? $this->descriptions->describe($scope->getType($node->expr)) : null;
		$errors = [];
		foreach ($summary->outputs as $name => [$description]) {
			$certainty = OnceFlags::certaintyOf($scope, $this->store->getOnceTargets(), $name);
			if ($certainty->yes()) {
				$certain = true;
			} elseif (
				$certainty->maybe()
				|| OnceFlags::mayBeDefinedByName($scope, $this->store->getOnceTargets(), $name)
			) {
				$certain = false;
			} else {
				$errors[] = [
					'orisai.spaghetti.headerOutputUndefined',
					sprintf('Variable $%s declared as output by the file header is not defined %s.', $name, $where),
					self::Tip,
					$node->getStartLine(),
					$name,
					null,
					$position,
					$where,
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
					self::possiblyUndefined($name, $where),
					self::Tip,
					$node->getStartLine(),
					$name,
					null,
					$position,
					$where,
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
				self::Tip,
				$node->getStartLine(),
				$name,
				$this->descriptions->describe(TypeCombinator::remove($given, $declared)),
				$position,
				$where,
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
