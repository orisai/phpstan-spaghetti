<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Typing;

use PhpParser\Node\Expr;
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
use function array_filter;
use function array_values;
use function is_array;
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
		$write = $stmt->getAttribute(OutputWriters::Attribute);
		if ($stmt->seed === Seed::Wrote && is_array($write)) {
			/** @var array{string, int, bool} $write */
			return new InternalStatementResult(
				$scope->applySpecifiedTypes($this->effects->wrote($write, $scope)),
				false,
				false,
				[],
				[],
				[],
			);
		}

		$include = $stmt->getAttribute(SeedVisitor::IncludeAttribute);
		$default = $stmt->getAttribute(OptionalDefaults::Attribute);
		if (
			$stmt->seed === Seed::Defaulted
			&& is_array($default)
			&& is_string($default[0] ?? null)
			&& ($default[1] ?? null) instanceof Expr
		) {
			$specified = $this->effects->defaulted($default[0], $default[1], $scope);
		} else {
			$specified = $this->effects->specify(
				$stmt->seed,
				$include instanceof Include_ ? $include : null,
				$scope,
			);
		}

		$written = null;
		if ($include instanceof Include_ && $stmt->seed === Seed::Leave) {
			$names = $include->getAttribute(OutputWriters::IncludeAttribute);
			$written = is_array($names)
				? $this->effects->wroteByInclude($include, array_values(array_filter($names, 'is_string')), $scope)
				: null;
		}

		if ($specified !== null) {
			$applied = $scope->applySpecifiedTypes($specified);
			foreach ($specified->getSureTypes() as [$expr, $type]) {
				if (!$expr instanceof Variable || !is_string($expr->name) || $type instanceof NeverType) {
					continue;
				}

				$certainty = $applied->hasVariableType($expr->name);
				if ($certainty->no()) {
					continue;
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

		if ($written !== null) {
			$scope = $scope->applySpecifiedTypes($written);
		}

		return new InternalStatementResult($scope, false, false, [], [], []);
	}

}
