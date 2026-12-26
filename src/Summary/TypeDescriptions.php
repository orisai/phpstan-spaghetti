<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Summary;

use PHPStan\PhpDoc\TypeStringResolver;
use PHPStan\Type\ErrorType;
use PHPStan\Type\GeneralizePrecision;
use PHPStan\Type\Generic\TemplateType;
use PHPStan\Type\LateResolvableType;
use PHPStan\Type\MixedType;
use PHPStan\Type\NeverType;
use PHPStan\Type\StaticType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\TypeTraverser;
use PHPStan\Type\UnionType;
use PHPStan\Type\VerbosityLevel;
use Throwable;
use function array_key_exists;
use function array_shift;
use function count;
use function spl_object_id;
use function strlen;

/**
 * Types as PHPStan's precise description, with fully qualified class names, read back in the global namespace.
 */
final class TypeDescriptions
{

	/** The most types whose description is remembered, as the scopes of a file pass the same ones to each include. */
	private const Remembered = 1_024;

	private TypeStringResolver $resolver;

	/** @var array<string, Type|null> */
	private array $resolved = [];

	/** @var array<string, bool> */
	private array $grows = [];

	/** @var array<int, array{Type, string}> by the id of the type */
	private array $described = [];

	public function __construct(TypeStringResolver $resolver)
	{
		$this->resolver = $resolver;
	}

	public function describe(Type $type): string
	{
		$id = spl_object_id($type);
		if (!isset($this->described[$id])) {
			if (count($this->described) === self::Remembered) {
				$this->described = [];
			}

			$this->described[$id] = [$type, $this->descriptionOf($type)];
		}

		return $this->described[$id][1];
	}

	private function descriptionOf(Type $type): string
	{
		// $this and static of the including class are the class itself in the included file, a template type its
		// bound there, and a conditional, key-of or value-of type is what it resolves to.
		$type = TypeTraverser::map($type, static function (Type $type, callable $traverse): Type {
			if ($type instanceof StaticType) {
				return $traverse($type->getStaticObjectType());
			}

			if ($type instanceof TemplateType) {
				return $traverse($type->getBound());
			}

			if ($type instanceof LateResolvableType) {
				return $traverse($type->resolve());
			}

			if ($type instanceof ErrorType || ($type instanceof NeverType && !$type->isExplicit())) {
				return new MixedType();
			}

			return $traverse($type);
		});

		// What does not read back as the same type or a wider one degrades to a wider one, never to another type. A
		// recursive alias describes as its body, so what reads back describes one level deeper: its PHPDoc form
		// (__recursive<…>) does not grow.
		foreach ([$type, $type->generalize(GeneralizePrecision::lessSpecific())] as $candidate) {
			$description = $candidate->describe(VerbosityLevel::precise());
			$resolved = $this->read($description);
			$sound = $resolved !== null && $resolved->isSuperTypeOf($type)->yes();
			if ($sound && !$this->grows($description, $resolved)) {
				return $description;
			}

			$printed = (string) $candidate->toPhpDocNode();
			$read = $this->read($printed);
			if (
				$read !== null
				&& $read->isSuperTypeOf($type)->yes()
				&& (string) $read->toPhpDocNode() === $printed
			) {
				// What the PHPDoc form reads back as is anonymous and describes itself in a form of its own.
				$settled = $read->describe(VerbosityLevel::precise());
				$again = $this->read($settled);
				if ($again !== null && $again->isSuperTypeOf($type)->yes() && !$this->grows($settled, $again)) {
					return $settled;
				}

				return $printed;
			}

			if ($sound) {
				return $description;
			}
		}

		return 'mixed';
	}

	public function resolve(string $description): Type
	{
		return $this->read($description) ?? new MixedType();
	}

	/**
	 * @param non-empty-list<string> $descriptions
	 */
	public function union(array $descriptions): string
	{
		$types = [];
		$members = 0;
		foreach ($descriptions as $description) {
			$type = $this->resolve($description);
			$types[] = $type;
			$members += $type instanceof UnionType ? count($type->getTypes()) : 1;
		}

		// Members that do not merge with each other all at once do not merge one after another either; those that do may
		// merge into other types in another order.
		$union = TypeCombinator::union(...$types);
		if ($members !== ($union instanceof UnionType ? count($union->getTypes()) : 1)) {
			$union = array_shift($types);
			foreach ($types as $type) {
				$union = TypeCombinator::union($union, $type);
			}
		}

		return $this->describe($union);
	}

	private function read(string $description): ?Type
	{
		if (!isset($this->resolved[$description]) && !array_key_exists($description, $this->resolved)) {
			try {
				$type = $this->resolver->resolve($description);
			} catch (Throwable $e) {
				$type = null;
			}

			$this->resolved[$description] = $type instanceof ErrorType ? null : $type;
		}

		return $this->resolved[$description];
	}

	/**
	 * Whether what the description reads back as describes longer: a recursive type unfolded one level more.
	 */
	private function grows(string $description, Type $resolved): bool
	{
		return $this->grows[$description] ??= strlen(
			$resolved->describe(VerbosityLevel::precise()),
		) > strlen($description);
	}

}
