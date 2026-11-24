<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Summary;

use PHPStan\PhpDoc\TypeStringResolver;
use PHPStan\Type\ErrorType;
use PHPStan\Type\MixedType;
use PHPStan\Type\Type;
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
