<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Typing;

use PhpParser\Node\Expr;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\Include_;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Stmt;
use PHPStan\Analyser\ExpressionResultStorage;
use PHPStan\Analyser\InternalStatementResult;
use PHPStan\Analyser\MutatingScope;
use PHPStan\Analyser\NodeScopeResolver;
use PHPStan\Analyser\StatementContext;
use PHPStan\Analyser\StmtHandler;
use PHPStan\Node\InvalidateExprNode;
use PHPStan\Type\MixedType;
use PHPStan\Type\NeverType;
use function is_string;

/**
 * Applies the effects of a marker. A forwarded variable gets its type as a PHPDoc type with the native type mixed, as
 * a `@var` gives it.
 *
 * @implements StmtHandler<SeedStatement>
 */
final class SeedStatementHandler implements StmtHandler
{

	private SeedEffects $effects;

	public function __construct(SeedEffects $effects)
	{
		$this->effects = $effects;
	}

	public function supports(Stmt $stmt): bool
	{
		return $stmt instanceof SeedStatement;
	}

	public function processStmt(
		NodeScopeResolver $nodeScopeResolver,
		Stmt $stmt,
		MutatingScope $scope,
		ExpressionResultStorage $storage,
		callable $nodeCallback,
		StatementContext $context
	): InternalStatementResult
	{
		$include = $stmt->getAttribute(SeedVisitor::IncludeAttribute);
		/** @var array<string, array{list<Expr>, bool, bool}>|null $default */
		$default = $stmt->getAttribute(OptionalDefaults::Attribute);
		$included = $stmt->getAttribute(SeedVisitor::StatementAttribute);
		if ($included instanceof Stmt && $include instanceof Include_) {
			IncludedThrows::set($included, $this->effects->includeThrows($include, $scope));

			return new InternalStatementResult($scope, false, false, [], [], []);
		}

		if ($stmt->seed === Seed::Defaulted && $default !== null) {
			$specified = $this->effects->defaulted($default, $scope);
		} elseif ($stmt->seed === Seed::Named) {
			/** @var list<array{Expr, CallLike|null, int, bool}> $writes */
			$writes = $stmt->getAttribute(SeedVisitor::WritesAttribute);
			$specified = $this->effects->named($writes, $scope);
		} elseif ($stmt->seed === Seed::Reset) {
			/** @var array<string, bool> $flags */
			$flags = $stmt->getAttribute(SeedVisitor::FlagsAttribute);
			$specified = $this->effects->flags($flags, $scope);
		} else {
			$specified = $this->effects->specify(
				$stmt->seed,
				$include instanceof Include_ ? $include : null,
				$scope,
			);
		}

		if ($specified !== null) {
			$applied = $scope->applySpecifiedTypes($specified);
			foreach ($specified->getSureTypes() as [$expr, $type]) {
				if (!$expr instanceof Variable || !is_string($expr->name) || $type instanceof NeverType) {
					continue;
				}

				$certainty = $applied->hasVariableType($expr->name);
				if ($certainty->no()) {
					continue; // @codeCoverageIgnore a sure type defines the variable
				}

				$applied = $applied->assignVariable(
					$expr->name,
					$applied->getVariableType($expr->name),
					new MixedType(),
					$certainty,
				);
			}

			// What happens only on some paths: as an if without an else would merge it.
			$scope = $stmt->seed === Seed::EnterMaybe || $stmt->seed === Seed::LeaveMaybe
				? $scope->mergeWith($applied)
				: $applied;
		}

		if ($stmt->seed === Seed::LeaveMaybe && $include instanceof Include_) {
			foreach ($this->effects->touched($include, $scope) as $name) {
				$object = new Variable($name);
				$nodeScopeResolver->callNodeCallback($nodeCallback, new InvalidateExprNode($object), $scope, $storage);
				$scope = $scope->invalidateExpression($object, true);
			}
		}

		$entered = $stmt->seed === Seed::EnterMaybe ? $this->effects->entered($scope) : null;
		if ($entered !== null) {
			$scope = $scope->applySpecifiedTypes($entered);
		}

		return new InternalStatementResult($scope, false, false, [], [], []);
	}

}
