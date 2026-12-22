<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Seam\Effects;

/**
 * The variables a file's top level mentions, those whose value on entry flows in or may be read, and the names assigned
 * before each include; `all` and `dynamicReads` for a file reading by name.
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

	/** @var array<int, true> by position, the top-level reads of a variable maybe undefined there that no value passed reaches */
	public array $ownReads = [];

	/** @var array<int, true> by position, the top-level reads extract(), $$name or eval may have defined the variable for */
	public array $byNameReads = [];

	/** @var array<int, array<string, true>> by the position of each top-level include, the names assigned on every path before it */
	public array $assignedBefore = [];

}
