<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Seam\Effects;

use Closure;
use OriPhpstan\Spaghetti\Summary\EntryTypes;
use OriPhpstan\Spaghetti\Summary\SummaryValueExtension;
use OriPhpstan\Trace\Facts\VariableEffects;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use PHPStan\Analyser\Scope;
use PHPStan\Analyser\ScopeContext;
use PHPStan\Analyser\ScopeFactory;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Type\Type;
use function is_string;

/**
 * The classes the objects of a body may be of by the declared types: of its parameters, properties and callees.
 */
final class BodyTypes
{

	private ScriptTypes $types;

	private EntryTypes $entries;

	private ScopeFactory $scopeFactory;

	private ReflectionProvider $reflectionProvider;

	public function __construct(
		ScriptTypes $types,
		EntryTypes $entries,
		ScopeFactory $scopeFactory,
		ReflectionProvider $reflectionProvider
	)
	{
		$this->types = $types;
		$this->entries = $entries;
		$this->scopeFactory = $scopeFactory;
		$this->reflectionProvider = $reflectionProvider;
	}

	/**
	 * @param Closure(string): void $read
	 * @return Closure(Expr): list<ClassReflection>
	 */
	public function ofTopLevel(string $file, VariableEffects $effects, Closure $read): Closure
	{
		$classesOf = null;

		return function (Expr $object) use ($file, $effects, $read, &$classesOf): array {
			if ($classesOf === null) {
				$read(Dependencies::value(SummaryValueExtension::class, SummaryValueExtension::entryKey($file)));
				$classesOf = $this->types->classesOf($file, $this->scopeOf($file, null), $this->entries->of($file));
			}

			return $classesOf($object, $effects);
		};
	}

	/**
	 * @param ClassReflection|null $class the class of the body's code
	 * @return Closure(Expr): list<ClassReflection>
	 */
	public function ofBody(string $file, VariableEffects $effects, ?ClassReflection $class): Closure
	{
		$classesOf = null;

		return function (Expr $object) use ($file, $effects, $class, &$classesOf): array {
			if ($classesOf === null) {
				$scope = $this->scopeOf($file, $class);
				$classesOf = $this->types->classesOf($file, $scope, $this->parametersOf($effects, $class, $scope));
			}

			return $classesOf($object, $effects);
		};
	}

	private function scopeOf(string $file, ?ClassReflection $class): Scope
	{
		$scope = $this->scopeFactory->create(ScopeContext::create($file));

		return $class !== null ? $scope->enterClass($class) : $scope;
	}

	/**
	 * @return array<string, Type>
	 */
	private function parametersOf(VariableEffects $effects, ?ClassReflection $class, Scope $scope): array
	{
		$node = $effects->getNode();
		$declaration = null;
		if ($node instanceof Function_) {
			$name = $node->namespacedName ?? new Name($node->name->name);
			$declaration = $this->reflectionProvider->hasFunction($name, null)
				? $this->reflectionProvider->getFunction($name, null)
				: null;
		} elseif ($node instanceof ClassMethod && $class !== null && $class->hasNativeMethod($node->name->name)) {
			$declaration = $class->getNativeMethod($node->name->name);
		}

		$types = [];
		foreach ($declaration !== null ? $declaration->getVariants() : [] as $variant) {
			foreach ($variant->getParameters() as $parameter) {
				$types[$parameter->getName()] = $parameter->getType();
			}
		}

		foreach ($node->getParams() as $param) {
			if ($param->var instanceof Variable && is_string($param->var->name)) {
				$types[$param->var->name] ??= $scope->getFunctionType($param->type, false, $param->variadic);
			}
		}

		return $types;
	}

}
