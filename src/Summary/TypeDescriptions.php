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
use PHPStan\Type\TypeTraverser;
use PHPStan\Type\VerbosityLevel;
use Throwable;
use function array_key_exists;

/**
 * Types as PHPStan's precise description, with fully qualified class names, read back in the global namespace.
 */
final class TypeDescriptions
{

	private TypeStringResolver $resolver;

	/** @var array<string, Type|null> */
	private array $resolved = [];

	public function __construct(TypeStringResolver $resolver)
	{
		$this->resolver = $resolver;
	}

	public function describe(Type $type): string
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

		// What does not read back as the same type or a wider one degrades to a wider one, never to another type.
		foreach ([$type, $type->generalize(GeneralizePrecision::lessSpecific())] as $candidate) {
			$description = $candidate->describe(VerbosityLevel::precise());
			$resolved = $this->read($description);
			if ($resolved !== null && $resolved->isSuperTypeOf($type)->yes()) {
				return $description;
			}
		}

		return 'mixed';
	}

	public function resolve(string $description): Type
	{
		return $this->read($description) ?? new MixedType();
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

}
