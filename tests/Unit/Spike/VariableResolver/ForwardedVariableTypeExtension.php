<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Spike\VariableResolver;

use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Variable;
use PHPStan\Analyser\Scope;
use PHPStan\PhpDoc\TypeStringResolver;
use PHPStan\Type\ExpressionTypeResolverExtension;
use PHPStan\Type\Type;
use function basename;
use function is_string;

final class ForwardedVariableTypeExtension implements ExpressionTypeResolverExtension
{

	public const Entry = [
		'target.php' => ['count' => 'int', 'user' => 'stdClass|null'],
	];

	private TypeStringResolver $types;

	public function __construct(TypeStringResolver $types)
	{
		$this->types = $types;
	}

	public function getType(Expr $expr, Scope $scope): ?Type
	{
		if (
			!$expr instanceof Variable
			|| !is_string($expr->name)
			|| $scope->getFunction() !== null
			|| $scope->hasVariableType($expr->name)->yes()
		) {
			return null;
		}

		$type = self::Entry[basename($scope->getFile())][$expr->name] ?? null;

		return $type === null ? null : $this->types->resolve($type);
	}

}
