<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Rule;

use OriPhpstan\Spaghetti\Includes\SiteFile;
use OriPhpstan\Spaghetti\Seam\Effects\ScriptGlobals;
use OriPhpstan\Spaghetti\Seam\SentText;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use OriPhpstan\Spaghetti\Summary\SummaryValueExtension;
use OriPhpstan\Spaghetti\Summary\TypeDescriptions;
use OriPhpstan\Spaghetti\Typing\DefinedGlobals;
use OriPhpstan\Spaghetti\Typing\SeedEffects;
use OriPhpstan\Spaghetti\Typing\SeedVisitor;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Include_;
use PhpParser\NodeFinder;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\Scope;
use PHPStan\Node\Expr\TypeExpr;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleLevelHelper;
use PHPStan\Type\ErrorType;
use PHPStan\Type\MixedType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\VerbosityLevel;
use function array_diff_key;
use function array_keys;
use function array_map;
use function is_string;
use function sprintf;

/**
 * An include at the top level of an included file that leaves an input its header declares with a type the header does
 * not accept, as HeaderVariableAssignTypeRule reports the file's own assignments.
 *
 * @phpstan-import-type Places from WritePlaces
 *
 * @implements Rule<Include_>
 */
final class HeaderVariableIncludeTypeRule implements Rule
{

	private SummaryStore $store;

	private TypeDescriptions $descriptions;

	private RuleLevelHelper $ruleLevelHelper;

	private SeedEffects $effects;

	private WritePlaces $places;

	private DefinedGlobals $definedGlobals;

	private ScriptGlobals $scripts;

	private SiteFile $siteFile;

	public function __construct(
		SummaryStore $store,
		TypeDescriptions $descriptions,
		RuleLevelHelper $ruleLevelHelper,
		SeedEffects $effects,
		WritePlaces $places,
		DefinedGlobals $definedGlobals,
		ScriptGlobals $scripts,
		SiteFile $siteFile
	)
	{
		$this->store = $store;
		$this->descriptions = $descriptions;
		$this->ruleLevelHelper = $ruleLevelHelper;
		$this->effects = $effects;
		$this->places = $places;
		$this->definedGlobals = $definedGlobals;
		$this->scripts = $scripts;
		$this->siteFile = $siteFile;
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
		if ($scope->getFunction() !== null || $scope->isInAnonymousFunction()) {
			return [];
		}

		$file = $this->siteFile->of($scope);
		$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::headerKey($file));
		$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::entryKey($file));
		$summary = $this->store->get($file);
		if ($summary === null || !$summary->included) {
			return [];
		}

		// An output is checked where the file leaves to the includer (HeaderOutputEndCollector).
		$inputs = array_diff_key($summary->header, $summary->outputs);
		$result = $node->getAttribute(SeedVisitor::AssignedAttribute);
		if (is_string($result)) {
			unset($inputs[$result]);
		}

		if ($inputs === []) {
			return [];
		}

		$writes = $this->effects->includeWrites($node, array_keys($inputs), $scope);
		$errors = [];
		foreach ($inputs as $name => [$description]) {
			$declared = $this->descriptions->resolve($description);
			$error = isset($writes[$name])
				? $this->writeError($node, $name, $declared, $writes[$name], $scope)
				: null;
			$error ??= $this->globalError($node, $name, $declared, $scope);
			if ($error !== null) {
				$errors[] = $error;
			}
		}

		return $errors;
	}

	/**
	 * @param array{bool, Type|null, list<string>|null} $write as SeedEffects::includeWrites()
	 * @param Scope&DependencyTracker $scope
	 */
	private function writeError(
		Include_ $include,
		string $name,
		Type $declared,
		array $write,
		Scope $scope
	): ?IdentifierRuleError
	{
		[$certain, $assigned, $targets] = $write;
		if ($assigned === null || !$this->isRefused($assigned, $declared, $scope)) {
			return null;
		}

		$beyond = TypeCombinator::remove($assigned, $declared);
		// What the variable had before is not of the include.
		if (
			!$certain
			&& $targets !== null
			&& $scope->hasVariableType($name)->yes()
			&& $scope->getVariableType($name)->isSuperTypeOf($beyond)->yes()
		) {
			return null;
		}

		return $this->error(
			$name,
			$declared,
			$assigned,
			$certain && $this->scripts->surelyRuns($this->siteFile->of($scope), $include->getStartFilePos()),
			$targets !== null
				? WritePlaces::describe(
					$this->places->explaining($this->places->of($name, $targets, $scope), $declared, $beyond),
				)
				: 'an include the package cannot follow',
			'',
		);
	}

	/**
	 * @param Scope&DependencyTracker $scope
	 */
	private function globalError(
		Include_ $include,
		string $name,
		Type $declared,
		Scope $scope
	): ?IdentifierRuleError
	{
		if (!$this->definedGlobals->isInGlobalScope($scope)) {
			return null;
		}

		$types = [];
		$places = [];
		foreach ($this->definedGlobals->valuesLeftByInclude($include, $name, $scope) as [$chain, $value]) {
			$type = $value !== null && self::isOfAnyScope($value) ? $scope->getType($value) : new MixedType();
			if ($this->isRefused($type, $declared, $scope)) {
				$types[] = $type;
				$places[] = [array_map([$this->places, 'relative'], $chain), false, null];
			}
		}

		return $types !== []
			? $this->error(
				$name,
				$declared,
				TypeCombinator::union(...$types),
				false,
				WritePlaces::describe($places),
				sprintf(' A function called there writes it as a global (global $%s).', $name),
			)
			: null;
	}

	/**
	 * Whether the value has the same type wherever it is evaluated: it names no variable and no class by its place.
	 */
	private static function isOfAnyScope(Expr $value): bool
	{
		return (new NodeFinder())->findFirst(
			[$value],
			static fn (Node $node): bool => $node instanceof Expr\Variable
				|| ($node instanceof Node\Name && $node->isSpecialClassName())
				|| $node instanceof Node\Scalar\MagicConst,
		) === null;
	}

	private function isRefused(Type $type, Type $declared, Scope $scope): bool
	{
		$found = $this->ruleLevelHelper->findTypeToCheck(
			$scope,
			new TypeExpr($type),
			'',
			static fn (Type $type): bool => $declared->isSuperTypeOf($type)->yes(),
		);

		return !$found->getType() instanceof ErrorType && !$declared->isSuperTypeOf($type)->yes();
	}

	private function error(
		string $name,
		Type $declared,
		Type $assigned,
		bool $certain,
		string $by,
		string $tip
	): IdentifierRuleError
	{
		$verbosity = VerbosityLevel::getRecommendedLevelByType($declared, $assigned);

		return Findings::message(sprintf(
			'Variable $%s declared by the file header expects %s, %s %s by %s.',
			$name,
			$declared->describe($verbosity),
			$assigned->describe($verbosity),
			$certain ? 'assigned' : 'possibly assigned',
			$by,
		))
			->identifier(
				$certain ? 'orisai.spaghetti.headerVariableAssignType' : 'orisai.spaghetti.headerVariablePossiblyAssignType',
			)
			->tip(SentText::readable('The include sites continue with what is assigned.' . $tip))
			->build();
	}

}
