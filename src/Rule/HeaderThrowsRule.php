<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Rule;

use OriPhpstan\Spaghetti\Includes\SiteFile;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use OriPhpstan\Spaghetti\Summary\SummaryValueExtension;
use OriPhpstan\Spaghetti\Summary\TypeDescriptions;
use OriPhpstan\Spaghetti\Typing\SeedVisitor;
use PhpParser\Node;
use PhpParser\Node\Stmt;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\NodeScopeResolver;
use PHPStan\Analyser\Scope;
use PHPStan\Analyser\ScopeContext;
use PHPStan\Analyser\ScopeFactory;
use PHPStan\Analyser\StatementContext;
use PHPStan\Analyser\ThrowPoint;
use PHPStan\DependencyInjection\Container;
use PHPStan\Node\FileNode;
use PHPStan\Rules\Exceptions\ExceptionTypeResolver;
use PHPStan\Rules\Exceptions\MissingCheckedExceptionInThrowsCheck;
use PHPStan\Rules\Exceptions\ThrowsVoidFunctionWithExplicitThrowPointRule;
use PHPStan\Rules\Exceptions\TooWideFunctionThrowTypeRule;
use PHPStan\Rules\Exceptions\TooWideThrowTypeCheck;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Type\Type;
use PHPStan\Type\TypeUtils;
use PHPStan\Type\VerbosityLevel;
use function sprintf;

/**
 * The `@throws` of an included file's header against its top level, as PHPStan judges the `@throws` of a function: with
 * its checks, its `exceptions` parameters, its identifiers and on the levels of its rules.
 *
 * @implements Rule<FileNode>
 */
final class HeaderThrowsRule implements Rule
{

	private SummaryStore $store;

	private SiteFile $siteFile;

	private TypeDescriptions $descriptions;

	private NodeScopeResolver $nodeScopeResolver;

	private ScopeFactory $scopeFactory;

	private MissingCheckedExceptionInThrowsCheck $missingCheck;

	private TooWideThrowTypeCheck $tooWideCheck;

	private ExceptionTypeResolver $exceptionTypeResolver;

	private bool $missing;

	private bool $tooWide;

	private bool $void;

	public function __construct(
		SummaryStore $store,
		SiteFile $siteFile,
		TypeDescriptions $descriptions,
		NodeScopeResolver $nodeScopeResolver,
		ScopeFactory $scopeFactory,
		MissingCheckedExceptionInThrowsCheck $missingCheck,
		TooWideThrowTypeCheck $tooWideCheck,
		ExceptionTypeResolver $exceptionTypeResolver,
		Container $container,
		bool $missingCheckedExceptionInThrows,
		bool $tooWideThrowType
	)
	{
		$this->store = $store;
		$this->siteFile = $siteFile;
		$this->descriptions = $descriptions;
		$this->nodeScopeResolver = $nodeScopeResolver;
		$this->scopeFactory = $scopeFactory;
		$this->missingCheck = $missingCheck;
		$this->tooWideCheck = $tooWideCheck;
		$this->exceptionTypeResolver = $exceptionTypeResolver;
		$this->missing = $missingCheckedExceptionInThrows;
		$this->tooWide = $tooWideThrowType
			&& $container->findServiceNamesByType(TooWideFunctionThrowTypeRule::class) !== [];
		$this->void = $container->findServiceNamesByType(ThrowsVoidFunctionWithExplicitThrowPointRule::class) !== [];
	}

	public function getNodeType(): string
	{
		return FileNode::class;
	}

	/**
	 * @param Scope&DependencyTracker $scope
	 */
	public function processNode(Node $node, Scope $scope): array
	{
		$file = $this->siteFile->of($scope);
		$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::headerKey($file));
		$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::entryKey($file));
		$summary = $this->store->get($file);
		if (
			$summary === null
			|| !$summary->included
			|| (
				$summary->header === []
				&& $summary->outputs === []
				&& $summary->clobbered === []
			)
		) {
			return [];
		}

		[$description, $line] = $this->store->signatureOf($file)['throws'] ?? [null, 0];
		$declared = $description !== null ? $this->descriptions->resolve($description) : null;
		$void = $this->void && $declared !== null && $declared->isVoid()->yes();
		$tooWide = $this->tooWide && $declared !== null;
		if (!$this->missing && !$tooWide && !$void) {
			return [];
		}

		$throwPoints = $this->throwPoints($node, $scope->getFile());

		return [
			...($void ? $this->thrownDespiteVoid($throwPoints) : []),
			...($this->missing ? $this->missing($declared, $throwPoints) : []),
			...($tooWide ? $this->notThrown($declared, $line, $throwPoints) : []),
		];
	}

	/**
	 * What the top level throws and does not catch: PHPStan gives a file no node with it, so the file is walked again.
	 *
	 * @return list<ThrowPoint>
	 */
	private function throwPoints(FileNode $node, string $file): array
	{
		$scope = $this->scopeFactory->create(ScopeContext::create($file));
		/** @var list<Stmt> $nodes */
		$nodes = $node->getNodes();
		$scripts = [[$nodes, $scope]];
		foreach ($nodes as $stmt) {
			if ($stmt instanceof Stmt\Namespace_) {
				$scripts[] = [$stmt->stmts, $scope->enterNamespace(
					$stmt->name !== null ? $stmt->name->toString() : '',
				)];
			}
		}

		$throwPoints = [];
		foreach ($scripts as [$stmts, $entered]) {
			$result = $this->nodeScopeResolver->processStmtNodes(
				$node,
				$stmts,
				$entered,
				static function (): void {
					// Only the result counts.
				},
				StatementContext::createTopLevel(),
			);
			foreach ($result->getThrowPoints() as $throwPoint) {
				// PHPStan takes the header for the @throws of the empty statement holding it.
				if ($throwPoint->getNode()->getAttribute(SeedVisitor::HeaderAttribute) !== true) {
					$throwPoints[] = $throwPoint;
				}
			}
		}

		return $throwPoints;
	}

	/**
	 * As ThrowsVoidFunctionWithExplicitThrowPointRule.
	 *
	 * @param list<ThrowPoint> $throwPoints
	 * @return list<IdentifierRuleError>
	 */
	private function thrownDespiteVoid(array $throwPoints): array
	{
		$errors = [];
		foreach ($throwPoints as $throwPoint) {
			if (!$throwPoint->isExplicit()) {
				continue;
			}

			foreach (TypeUtils::flattenTypes($throwPoint->getType()) as $type) {
				if ($this->missing && $this->isChecked($type, $throwPoint->getScope())) {
					continue;
				}

				$errors[] = Findings::message(sprintf(
					'File throws exception %s but its header contains @throws void.',
					$type->describe(VerbosityLevel::typeOnly()),
				))
					->identifier('throws.void')
					->line($throwPoint->getNode()->getStartLine())
					->build();
			}
		}

		return $errors;
	}

	private function isChecked(Type $type, Scope $scope): bool
	{
		$classes = $type->getObjectClassNames();
		foreach ($classes as $class) {
			if (!$this->exceptionTypeResolver->isCheckedException($class, $scope)) {
				return false;
			}
		}

		return $classes !== [];
	}

	/**
	 * As MissingCheckedExceptionInFunctionThrowsRule.
	 *
	 * @param list<ThrowPoint> $throwPoints
	 * @return list<IdentifierRuleError>
	 */
	private function missing(?Type $declared, array $throwPoints): array
	{
		$errors = [];
		foreach ($this->missingCheck->check($declared, $throwPoints) as [$class, $node]) {
			$errors[] = Findings::message(sprintf(
				'File throws checked exception %s but it\'s missing from the @throws tag of its header.',
				$class,
			))
				->identifier('missingType.checkedException')
				->line($node->getStartLine())
				->build();
		}

		return $errors;
	}

	/**
	 * As TooWideFunctionThrowTypeRule.
	 *
	 * @param list<ThrowPoint> $throwPoints
	 * @return list<IdentifierRuleError>
	 */
	private function notThrown(Type $declared, int $line, array $throwPoints): array
	{
		$errors = [];
		foreach ($this->tooWideCheck->check($declared, $throwPoints) as $class) {
			$errors[] = Findings::message(sprintf(
				'File has %s in the @throws tag of its header but it\'s not thrown.',
				$class,
			))
				->identifier('throws.unusedType')
				->line($line)
				->build();
		}

		return $errors;
	}

}
