<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Spike\StmtHandler;

use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;
use PHPStan\Analyser\ExpressionResultStorage;
use PHPStan\Analyser\InternalStatementResult;
use PHPStan\Analyser\MutatingScope;
use PHPStan\Analyser\NodeScopeResolver;
use PHPStan\Analyser\StatementContext;
use PHPStan\Analyser\StmtHandler;
use PHPStan\PhpDoc\TypeStringResolver;
use PHPStan\TrinaryLogic;
use function basename;

/**
 * @implements StmtHandler<SeedStatement>
 */
final class SeedStatementHandler implements StmtHandler
{

	private const Entry = [
		'target.php' => ['a' => ['int', true], 'b' => ['string', false]],
	];

	private const Exit = [
		'writes.php' => ['written' => ['float', true], 'removed' => null],
	];

	private TypeStringResolver $types;

	public function __construct(TypeStringResolver $types)
	{
		$this->types = $types;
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
		$include = $stmt->include;
		if ($include === null) {
			$variables = self::Entry[basename($scope->getFile())] ?? [];
		} else {
			$path = $include->expr instanceof Concat && $include->expr->right instanceof String_
				? $include->expr->right->value
				: '';
			$variables = self::Exit[basename($path)] ?? [];
		}

		foreach ($variables as $name => $variable) {
			if ($variable === null) {
				$scope = $scope->invalidateExpression(new Variable($name));

				continue;
			}

			$type = $this->types->resolve($variable[0]);
			$scope = $scope->assignVariable(
				$name,
				$type,
				$type,
				$variable[1] ? TrinaryLogic::createYes() : TrinaryLogic::createMaybe(),
			);
		}

		return new InternalStatementResult($scope, false, false, [], [], []);
	}

}
