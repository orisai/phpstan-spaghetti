<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Summary;

use PHPStan\PhpDoc\TypeStringResolver;
use PHPStan\Type\ErrorType;
use PHPStan\Type\MixedType;
use PHPStan\Type\StaticType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeTraverser;
use PHPStan\Type\VerbosityLevel;
use Throwable;

final class TypeDescriptions
{

	private TypeStringResolver $resolver;

	/** @var array<string, Type> */
	private array $resolved = [];

	public function __construct(TypeStringResolver $resolver)
	{
		$this->resolver = $resolver;
	}

	public function describe(Type $type): string
	{
		// $this and static of the including class are the class itself in the included file.
		$type = TypeTraverser::map($type, static function (Type $type, callable $traverse): Type {
			if ($type instanceof StaticType) {
				return $traverse($type->getStaticObjectType());
			}

			return $traverse($type);
		});

		return $type->describe(VerbosityLevel::precise());
	}

	public function resolve(string $description): Type
	{
		if (isset($this->resolved[$description])) {
			return $this->resolved[$description];
		}

		try {
			$type = $this->resolver->resolve($description);
		} catch (Throwable $e) {
			$type = new MixedType();
		}

		if ($type instanceof ErrorType) {
			$type = new MixedType();
		}

		return $this->resolved[$description] = $type;
	}

}
