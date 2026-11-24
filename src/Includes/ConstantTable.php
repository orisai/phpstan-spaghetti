<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Includes;

use OriPhpstan\Spaghetti\Summary\SummaryStore;
use PHPStan\DependencyInjection\Container;
use function ltrim;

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
