<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Summary;

use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\Container;
use PHPStan\Reflection\ExtendedMethodReflection;
use PHPStan\Reflection\ExtendedParameterReflection;
use PHPStan\Reflection\FunctionReflection;
use PHPStan\Reflection\ParameterReflection;
use PHPStan\Reflection\ParametersAcceptor;
use PHPStan\Reflection\ParametersAcceptorSelector;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Type\FunctionParameterOutTypeExtension;
use PHPStan\Type\MethodParameterOutTypeExtension;
use PHPStan\Type\StaticMethodParameterOutTypeExtension;
use function count;
use function end;

// Whether the callee promises a by-reference write PHPStan made after a call: an out type (@param-out, a stub's or the
// signature map's), a parameter-out extension claiming the parameter, or PHPStan's own effect of the function on a
// parameter it does not write back by itself (sort(), array_push(), …).
final class ByReferencePromise
{

	private ReflectionProvider $reflectionProvider;

	private Container $container;

	/** @var array<string, array<mixed>> */
	private array $extensions = [];

	public function __construct(ReflectionProvider $reflectionProvider, Container $container)
	{
		$this->reflectionProvider = $reflectionProvider;
		$this->container = $container;
	}

	public function promised(Expr\CallLike $call, Scope $scope, int $argument): bool
	{
		[$callee, $variants, $namedVariants] = $this->callee($call, $scope);
		if ($variants === []) {
			return false;
		}

		$args = $call->getArgs();
		$acceptor = count($variants) === 1
			? $variants[0]
			: ParametersAcceptorSelector::selectFromArgs($scope, $args, $variants, $namedVariants);
		$parameter = self::parameter($acceptor, $args, $argument);
		if ($parameter === null) {
			return false;
		}

		if (!$parameter->passedByReference()->createsNewVariable()) {
			return true;
		}

		if ($parameter instanceof ExtendedParameterReflection && $parameter->getOutType() !== null) {
			return true;
		}

		if ($call instanceof Expr\FuncCall && $callee instanceof FunctionReflection) {
			foreach ($this->extensions('phpstan.functionParameterOutTypeExtension') as $extension) {
				if (
					$extension instanceof FunctionParameterOutTypeExtension
					&& $extension->isFunctionSupported($callee, $parameter)
				) {
					return true;
				}
			}
		} elseif ($call instanceof Expr\MethodCall && $callee instanceof ExtendedMethodReflection) {
			foreach ($this->extensions('phpstan.methodParameterOutTypeExtension') as $extension) {
				if (
					$extension instanceof MethodParameterOutTypeExtension
					&& $extension->isMethodSupported($callee, $parameter)
				) {
					return true;
				}
			}
		} elseif ($call instanceof Expr\StaticCall && $callee instanceof ExtendedMethodReflection) {
			foreach ($this->extensions('phpstan.staticMethodParameterOutTypeExtension') as $extension) {
				if (
					$extension instanceof StaticMethodParameterOutTypeExtension
					&& $extension->isStaticMethodSupported($callee, $parameter)
				) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * @return array{FunctionReflection|ExtendedMethodReflection|null, list<ParametersAcceptor>, list<ParametersAcceptor>|null}
	 */
	private function callee(Expr\CallLike $call, Scope $scope): array
	{
		$callee = null;
		if ($call instanceof Expr\FuncCall) {
			if (!$call->name instanceof Name) {
				$type = $scope->getType($call->name);

				return [null, $type->isCallable()->yes() ? $type->getCallableParametersAcceptors($scope) : [], null];
			}

			if ($this->reflectionProvider->hasFunction($call->name, $scope)) {
				$callee = $this->reflectionProvider->getFunction($call->name, $scope);
			}
		} elseif (
			($call instanceof Expr\MethodCall || $call instanceof Expr\NullsafeMethodCall)
			&& $call->name instanceof Identifier
		) {
			$callee = $scope->getMethodReflection($scope->getType($call->var), $call->name->toString());
		} elseif ($call instanceof Expr\StaticCall && $call->name instanceof Identifier) {
			$callee = $scope->getMethodReflection(
				$call->class instanceof Name ? $scope->resolveTypeByName($call->class) : $scope->getType($call->class),
				$call->name->toString(),
			);
		} elseif ($call instanceof Expr\New_ && $call->class instanceof Name) {
			$class = $scope->resolveName($call->class);
			if ($this->reflectionProvider->hasClass($class)) {
				$reflection = $this->reflectionProvider->getClass($class);
				if ($reflection->hasConstructor()) {
					$callee = $reflection->getConstructor();
				}
			}
		}

		if ($callee === null) {
			return [null, [], null];
		}

		return [$callee, $callee->getVariants(), $callee->getNamedArgumentsVariants()];
	}

	/**
	 * @param array<Arg> $args
	 */
	private static function parameter(ParametersAcceptor $acceptor, array $args, int $argument): ?ParameterReflection
	{
		$parameters = $acceptor->getParameters();
		foreach ($args as $index => $arg) {
			if ($arg->value->getStartFilePos() !== $argument) {
				continue;
			}

			if ($arg->unpack) {
				return null;
			}

			if ($arg->name !== null) {
				foreach ($parameters as $parameter) {
					if ($parameter->getName() === $arg->name->toString()) {
						return $parameter;
					}
				}

				return $acceptor->isVariadic() && $parameters !== [] ? end($parameters) : null;
			}

			if (isset($parameters[$index])) {
				return $parameters[$index];
			}

			return $acceptor->isVariadic() && $parameters !== [] ? end($parameters) : null;
		}

		return null;
	}

	/**
	 * @return array<mixed>
	 */
	private function extensions(string $tag): array
	{
		return $this->extensions[$tag] ??= $this->container->getServicesByTag($tag);
	}

}
