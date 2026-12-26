<?php

use PhpParser\Node\Expr\FuncCall;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\FunctionReflection;
use PHPStan\Type\Constant\ConstantStringType;
use PHPStan\Type\DynamicFunctionReturnTypeExtension;
use PHPStan\Type\Type;

/** Types two functions by what their bodies return, declaring one body by its file and the other by a value. */
final class BodyReturnTypeExtension implements DynamicFunctionReturnTypeExtension
{

	public function isFunctionSupported(FunctionReflection $functionReflection): bool
	{
		return $functionReflection->getName() === 'told' || $functionReflection->getName() === 'valued';
	}

	public function getTypeFromFunctionCall(
		FunctionReflection $functionReflection,
		FuncCall $functionCall,
		Scope $scope
	): ?Type
	{
		$file = (string) $functionReflection->getFileName();
		assert($scope instanceof DependencyTracker);
		if ($functionReflection->getName() === 'told') {
			$scope->trackFileDependency($file);
		} else {
			$scope->trackValueDependency(BodyValueExtension::class, $file);
		}

		return new ConstantStringType(BodyValueExtension::returnedIn($file, $functionReflection->getName()));
	}

}
