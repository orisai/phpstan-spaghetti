<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Summary;

use OriPhpstan\Spaghetti\Seam\Effects\ReadVariables;
use function array_fill_keys;
use function array_key_exists;

/**
 * Whether the file being walked may have defined a variable itself before a read or an include: the origins of the
 * per-file facts, with what the walk saw the arguments and the includes define.
 *
 * @phpstan-import-type Origins from ReadVariables
 */
final class OwnDefinitions
{

	/** @var array<int, true> */
	private array $arguments = [];

	/** @var array<int, array<string, true>> */
	private array $includes = [];

	/** @var array<int, true> */
	private array $opaqueIncludes = [];

	/** @var array<int, array<string, true>|null> */
	private array $named = [];

	/**
	 * A write PHPStan saw, by the position of its variable.
	 */
	public function written(int $position): void
	{
		$this->arguments[$position] = true;
	}

	/**
	 * What a write by name there may define.
	 *
	 * @param list<string>|null $names null for any
	 */
	public function named(int $position, ?array $names): void
	{
		$known = array_key_exists($position, $this->named) ? $this->named[$position] : [];
		$this->named[$position] = $names !== null && $known !== null ? $known + array_fill_keys($names, true) : null;
	}

	/**
	 * What a file included there leaves defined.
	 *
	 * @param list<string> $names
	 * @param bool $any whether it may have defined others
	 */
	public function included(int $position, array $names, bool $any): void
	{
		foreach ($names as $name) {
			$this->includes[$position][$name] = true;
		}

		if ($any) {
			$this->opaqueIncludes[$position] = true;
		}
	}

	/**
	 * @param Origins|null $origins
	 */
	public function defines(?array $origins, string $name): bool
	{
		if ($origins === null) {
			return false;
		}

		if ($origins['defined']) {
			return true;
		}

		foreach ($origins['arguments'] as $position) {
			if (isset($this->arguments[$position])) {
				return true;
			}
		}

		foreach ($origins['includes'] as $position) {
			if (isset($this->includes[$position][$name])) {
				return true;
			}
		}

		foreach ($origins['byName'] as $position) {
			if (isset($this->named[$position][$name])) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a write of a name not known, there or in an included file, may have defined the variable.
	 *
	 * @param Origins|null $origins
	 */
	public function mayDefine(?array $origins): bool
	{
		if ($origins === null) {
			return false;
		}

		foreach ($origins['includes'] as $position) {
			if (isset($this->opaqueIncludes[$position])) {
				return true;
			}
		}

		foreach ($origins['byName'] as $position) {
			if (!isset($this->named[$position])) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @return array<string, true> the names a file included on some path leaves defined
	 */
	public function ofIncludes(): array
	{
		$names = [];
		foreach ($this->includes as $included) {
			$names += $included;
		}

		return $names;
	}

}
