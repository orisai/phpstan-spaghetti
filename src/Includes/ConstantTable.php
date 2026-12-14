<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Includes;

use OriPhpstan\Spaghetti\Summary\SummaryStore;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PHPStan\DependencyInjection\Container;
use function ltrim;
use function strtolower;

final class ConstantTable
{

	private ?Container $container;

	/** @var array<string, list<string>|null>|null */
	private ?array $constants = null;

	public function __construct(?Container $container)
	{
		$this->container = $container;
	}

	/**
	 * @param array<string, list<string>|null> $constants
	 */
	public function replace(array $constants): void
	{
		$this->constants = $constants;
	}

	/**
	 * @return array<string, list<string>|null>
	 */
	public function all(): array
	{
		return $this->constants ?? [];
	}

	/**
	 * The key of a class constant of a named class in the table.
	 *
	 * @param string|null $class the class self and static name
	 */
	public static function classConstantName(Expr $expr, ?string $class): ?string
	{
		if (!$expr instanceof ClassConstFetch || !$expr->class instanceof Name || !$expr->name instanceof Identifier) {
			return null;
		}

		$className = $expr->class->toLowerString();
		if ($className === 'self' || $className === 'static') {
			if ($class === null) {
				return null;
			}

			$className = $class;
		} elseif ($className === 'parent') {
			return null;
		}

		return strtolower(ltrim($className, '\\')) . '::' . $expr->name->toString();
	}

	/**
	 * @return list<string>|null
	 */
	public function get(string $name): ?array
	{
		if ($this->constants === null && $this->container !== null) {
			$this->container->getByType(SummaryStore::class)->ensureBuilt();
		}

		return $this->constants[ltrim($name, '\\')] ?? null;
	}

}
