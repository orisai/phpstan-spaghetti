<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Seam\Effects;

/**
 * The variables a file's top level mentions, those whose value on entry flows in or may be read, and the names assigned
 * before each include; `all` and `valuesAll` for a file reading by name.
 */
final class ReadVariables
{

	public const Passed = 1;

	public const Unset = 2;

	public const Written = 4;

	public const Argument = 8;

	/** @var array<string, true> */
	public array $names = [];

	/** @var array<string, true> the names without those assigned on every path before any read, the end and a return */
	public array $forwarded = [];

	public bool $all = false;

	/** @var array<string, true> the values read at the top level or where it sees them (closure use, global) */
	public array $values = [];

	public bool $valuesAll = false;

	/** @var array<string, true> the names whose value on entry may reach a read at the top level, reads by name aside */
	public array $readFirst = [];

	/**
	 * @var array<int, int> by the position of each top-level read the variable may be undefined at, what may reach it:
	 *     the value the includer passes (`Passed`), an unset() of the file (`Unset`), a write of the file that names and
	 *     defines it (`Written`), a call that may take it or a place in it by reference (`Argument`)
	 */
	public array $undefinedReads = [];

	/** @var array<int, array<string, true>> by the position of each top-level include, the names assigned on every path before it */
	public array $assignedBefore = [];

}
