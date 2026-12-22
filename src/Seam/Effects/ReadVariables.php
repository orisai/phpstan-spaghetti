<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Seam\Effects;

/**
 * The variables a file's top level mentions, those whose value on entry flows in or may be read, and the names assigned
 * before each include; `all` and `dynamicReads` for a file reading by name.
 *
 * @phpstan-type Origins array{
 *     unset: bool,
 *     defined: bool,
 *     byName: bool,
 *     arguments: list<int>,
 *     includes: list<int>,
 * }
 */
final class ReadVariables
{

	/** @var array<string, true> */
	public array $names = [];

	/** @var array<string, true> the names without those assigned on every path before any read, the end and a return */
	public array $forwarded = [];

	public bool $all = false;

	/** @var array<string, true> the values read at the top level or where it sees them (closure use, global) */
	public array $values = [];

	/** @var array<int, array{string, int}> by position, the reads by name that may read any value: what reads, its line */
	public array $dynamicReads = [];

	/** @var array<string, true> the globals the file reads where it runs in a function */
	public array $globals = [];

	/** @var array<int, array{string, int}> as `$dynamicReads`, those that may read any global where it runs in a function */
	public array $dynamicGlobals = [];

	/** @var array<string, true> the names whose value on entry may reach a read at the top level, reads by name aside */
	public array $readFirst = [];

	/** @var array<string, true> the names a write of the top level leaves defined, arguments by reference aside */
	public array $defined = [];

	/**
	 * @var array<int, Origins> by position, what may have defined the variable of each top-level read: whether only an
	 *     unset() may leave it undefined there, whether a write naming and defining it or one by name (extract(), $$name,
	 *     eval) may be the last, and the positions of the arguments and the includes that may be
	 */
	public array $readOrigins = [];

	/** @var array<int, array<string, Origins>> by the position of each top-level include, per variable; '' for the others */
	public array $includeOrigins = [];

	/** @var array<int, array<string, true>> by the position of each top-level include, the names assigned on every path before it */
	public array $assignedBefore = [];

}
