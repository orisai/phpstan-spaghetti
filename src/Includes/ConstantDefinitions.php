<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Includes;

use function explode;
use function ltrim;
use function strpos;
use function substr;

/**
 * What the files define each constant as; an inherited class constant as the one of the class or interface declaring it.
 *
 * @phpstan-import-type Encoded from PathExpressions
 */
final class ConstantDefinitions
{

	public const Parent = 'parent::';

	/** @var array<string, list<array{Encoded, string}>> */
	private array $values = [];

	/** @var array<string, list<array{string|null, list<string>, string}>> by class the parent, the traits and the interfaces, the file */
	private array $classes = [];

	/**
	 * @param list<array{string, Encoded}> $constants
	 * @param list<array{string, string|null, list<string>}> $classes each with its parent, its traits and interfaces
	 */
	public function add(string $file, array $constants, array $classes): void
	{
		foreach ($constants as [$name, $value]) {
			$this->values[ltrim($name, '\\')][] = [$value, $file];
		}

		foreach ($classes as [$class, $parent, $others]) {
			$this->classes[$class][] = [$parent, $others, $file];
		}
	}

	/**
	 * @return list<array{Encoded, string}> each value with the file giving it
	 */
	public function of(string $name): array
	{
		if (isset($this->values[$name])) {
			return $this->values[$name];
		}

		$parts = explode('::', $name, 2);
		$constant = $parts[1] ?? '';
		$ofParent = strpos($constant, self::Parent) === 0;
		if ($ofParent) {
			$constant = substr($constant, 8);
		}

		$definitions = [];
		foreach ($this->classes[$parts[0]] ?? [] as [$parent, $others, $file]) {
			$inherited = $this->declaring($ofParent ? [$parent] : [...$others, $parent], $constant);
			if ($inherited === null) {
				return [];
			}

			$definitions[] = [['classConst', $inherited], $file];
		}

		return $definitions;
	}

	/**
	 * The constant of the first of the classes that has it, a constant of its own or an inherited one.
	 *
	 * @param list<string|null> $classes
	 */
	private function declaring(array $classes, string $constant): ?string
	{
		foreach ($classes as $class) {
			if ($class !== null && $this->has($class, $constant, [])) {
				return $class . '::' . $constant;
			}
		}

		return null;
	}

	/**
	 * @param array<string, true> $seen
	 */
	private function has(string $class, string $constant, array $seen): bool
	{
		if (isset($this->values[$class . '::' . $constant])) {
			return true;
		}

		if (isset($seen[$class])) {
			return false;
		}

		$seen[$class] = true;
		foreach ($this->classes[$class] ?? [] as [$parent, $others]) {
			foreach ([...$others, $parent] as $inherited) {
				if ($inherited !== null && $this->has($inherited, $constant, $seen)) {
					return true;
				}
			}
		}

		return false;
	}

}
