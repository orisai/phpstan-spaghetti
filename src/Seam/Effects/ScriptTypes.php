<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Seam\Effects;

use Closure;
use OriPhpstan\Trace\Facts\Reason;
use OriPhpstan\Trace\Facts\VariableEffect;
use OriPhpstan\Trace\Facts\VariableEffects;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Catch_;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\Foreach_;
use PhpParser\NodeFinder;
use PHPStan\Analyser\MutatingScope;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\ClassReflection;
use PHPStan\TrinaryLogic;
use PHPStan\Type\FileTypeMapper;
use PHPStan\Type\MixedType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\ObjectWithoutClassType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use function array_map;
use function assert;
use function in_array;
use function is_string;

/**
 * The type an expression of a file's top level, or of a body, has by what is assigned there to its variables, where
 * PHPStan has no scope yet.
 */
final class ScriptTypes
{

	/** How many assignments deep the values are followed. */
	private const Depth = 4;

	/** How many variables are looked up for one expression. */
	private const Lookups = 100;

	private FileTypeMapper $fileTypeMapper;

	private int $lookups = 0;

	public function __construct(FileTypeMapper $fileTypeMapper)
	{
		$this->fileTypeMapper = $fileTypeMapper;
	}

	/**
	 * @param Scope $scope where the file or the body starts
	 * @param array<string, Type> $entry the types the variables have there
	 * @return Closure(Expr, VariableEffects): list<ClassReflection> the classes an expression there may be of
	 */
	public function classesOf(string $file, Scope $scope, array $entry): Closure
	{
		return function (Expr $expression, VariableEffects $effects) use ($file, $scope, $entry): array {
			$this->lookups = 0;

			return TypeCombinator::intersect(
				$this->of($expression, $effects, $file, $scope, $entry, 0),
				new ObjectWithoutClassType(),
			)->getObjectClassReflections();
		};
	}

	/**
	 * @param array<string, Type> $entry
	 */
	private function of(
		Expr $expression,
		VariableEffects $effects,
		string $file,
		Scope $scope,
		array $entry,
		int $depth
	): Type
	{
		assert($scope instanceof MutatingScope);
		$variables = (new NodeFinder())->findInstanceOf([$expression], Variable::class);
		foreach ($variables as $variable) {
			if (!is_string($variable->name)) {
				return new MixedType();
			}

			if ($variable->name === 'this' && $scope->hasVariableType('this')->yes()) {
				continue;
			}

			$type = $this->ofVariable($variable, $variable->name, $effects, $file, $scope, $entry, $depth);
			$scope = $scope->assignVariable($variable->name, $type, $type, TrinaryLogic::createYes());
		}

		return $scope->getType($expression);
	}

	/**
	 * @param array<string, Type> $entry
	 */
	private function ofVariable(
		Variable $variable,
		string $name,
		VariableEffects $effects,
		string $file,
		Scope $scope,
		array $entry,
		int $depth
	): Type
	{
		$atEntry = $entry[$name] ?? new MixedType();
		$writes = self::writesOf($variable, $effects);
		if ($writes === null || $depth === self::Depth || ++$this->lookups > self::Lookups) {
			return new MixedType();
		}

		$types = [];
		foreach ($writes as $write) {
			$types[] = $write === null
				? $atEntry
				: $this->written($write, $variable, $effects, $file, $scope, $entry, $depth + 1);
		}

		return $types !== [] ? TypeCombinator::union(...$types) : $atEntry;
	}

	/**
	 * @param array<string, Type> $entry
	 */
	private function written(
		VariableEffect $write,
		Variable $variable,
		VariableEffects $effects,
		string $file,
		Scope $scope,
		array $entry,
		int $depth
	): Type
	{
		if ($write->getReason()->is(Reason::PARAMETER)) {
			return $entry[(string) $write->getName()] ?? new MixedType();
		}

		$node = $write->getPoint()->getNode();
		foreach ($effects->annotations() as $annotation) {
			$statement = $annotation->getPoint()->getNode();
			if (
				$statement instanceof Expression
				&& $statement->expr === $node
				&& $statement->getDocComment() !== null
				&& $annotation->getName() === $variable->name
			) {
				$tags = $this->fileTypeMapper->getResolvedPhpDoc(
					$file,
					null,
					null,
					null,
					$statement->getDocComment()->getText(),
				)->getVarTags();

				return isset($tags[$variable->name]) ? $tags[$variable->name]->getType() : new MixedType();
			}
		}

		$value = $write->getValue();
		if ($value !== null) {
			return $this->of($value, $effects, $file, $scope, $entry, $depth);
		}

		if ($node instanceof Catch_) {
			return TypeCombinator::union(...array_map(
				static fn (Name $class): Type => new ObjectType($class->toString()),
				$node->types,
			));
		}

		return $node instanceof Foreach_
			&& $node->valueVar instanceof Variable
			&& $node->valueVar->name === $variable->name
				? $this->of($node->expr, $effects, $file, $scope, $entry, $depth)->getIterableValueType()
				: new MixedType();
	}

	/**
	 * The expressions the variable may have its value of there.
	 *
	 * @return list<Expr>
	 */
	public static function valuesOf(Variable $variable, VariableEffects $effects): array
	{
		$values = [];
		foreach (self::writesOf($variable, $effects) ?? [] as $write) {
			$value = $write !== null ? $write->getValue() : null;
			if ($value !== null) {
				$values[] = $value;
			}
		}

		return $values;
	}

	/**
	 * Whether the variable holds there only closures and names the file gives it.
	 */
	public static function isCallable(Variable $variable, VariableEffects $effects): bool
	{
		$writes = self::writesOf($variable, $effects) ?? [];
		foreach ($writes as $write) {
			$value = $write !== null ? $write->getValue() : null;
			if ($value === null || !CalledBodies::isLiteral($value)) {
				return false;
			}
		}

		return $writes !== [];
	}

	/**
	 * The writes the variable may have its value of there, null among them for the one the file started with. What only
	 * may write it, a call or an include it is passed to, is taken to leave the type.
	 *
	 * @return list<VariableEffect|null>|null null where a reference may have written it
	 */
	private static function writesOf(Variable $variable, VariableEffects $effects): ?array
	{
		$name = $variable->name;
		if (!is_string($name)) {
			return null;
		}

		foreach ($effects->effectsOn($name) as $effect) {
			if ($effect->getVariable() !== $variable) {
				continue;
			}

			$reaching = $effects->flow()->reachingWrites($effect->getPoint(), $name);
			if ($reaching->getPartial() !== []) {
				return null;
			}

			$writes = [];
			foreach ($reaching->getWrites() as $write) {
				$written = $write->getEffect();
				if (
					$written === null
					|| !in_array($written->getKind(), [VariableEffect::MAY_WRITE, VariableEffect::WRITE_THROUGH], true)
				) {
					$writes[] = $written;
				}
			}

			return $writes;
		}

		return null;
	}

}
