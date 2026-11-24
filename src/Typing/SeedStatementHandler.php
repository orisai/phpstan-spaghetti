<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Typing;

use PhpParser\Node\Expr\Include_;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Stmt;
use PHPStan\Analyser\ExpressionResultStorage;
use PHPStan\Analyser\InternalStatementResult;
use PHPStan\Analyser\MutatingScope;
use PHPStan\Analyser\NodeScopeResolver;
use PHPStan\Analyser\StatementContext;
use PHPStan\Analyser\StmtHandler;
use PHPStan\Type\MixedType;
use PHPStan\Type\NeverType;
use function is_string;

/**
 * Applies the effects of a marker. A forwarded variable gets its type as a PHPDoc type, as a `@var` would give it:
 * PHP guarantees nothing about it natively, so its native type is mixed. Only the internal MutatingScope::assignVariable()
 * sets the two apart; a specifying extension's SpecifiedTypes always set both.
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
		$specified = $this->effects->specify(
			$stmt->method,
			$include instanceof Include_ ? $include : null,
			$scope,
		);
		if ($specified !== null) {
			$scope = $scope->applySpecifiedTypes($specified);
			foreach ($specified->getSureTypes() as [$expr, $type]) {
				if (!$expr instanceof Variable || !is_string($expr->name) || $type instanceof NeverType) {
					continue;
				}

				$certainty = $scope->hasVariableType($expr->name);
				if ($certainty->no()) {
					continue;
				}

				$scope = $scope->assignVariable(
					$expr->name,
					$scope->getVariableType($expr->name),
					new MixedType(),
					$certainty,
				);
			}
		}

		return new InternalStatementResult($scope, false, false, [], [], []);
	}

}
