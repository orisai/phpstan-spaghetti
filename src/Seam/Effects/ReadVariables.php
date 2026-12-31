<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Seam\Effects;

/**
 * The variables a file's top level mentions, those whose value on entry flows in or may be read, and the names assigned
 * before each include; `all` and `dynamicReads` for a file reading by name.
 *
 * @phpstan-type Origins array{
 *     unset: bool,
 *     defined: bool,
 *     byName: list<int>,
 *     arguments: list<int>,
 *     includes: list<int>,
 * }
 * @phpstan-type ByName array{
 *     what: string,
 *     keys: list<string>,
 *     of: list<string>|null,
 *     arrays: bool,
 *     global: bool,
 *     assigned: array<string, true>,
 * }
 */
final class ReadVariables
{

	/** @var array<string, true> */
	public array $names = [];

	/** @var array<string, true> the names without those assigned on every path before any read, the end and a return */
	public array $forwarded = [];

	/** @var array<string, true> the names whose value on entry may be the one at a throw of the top level */
	public array $thrown = [];

	public bool $all = false;

	/** @var array<string, true> the values read at the top level or where it sees them (closure use, global) */
	public array $values = [];

	/** @var array<string, true> those of the values read only as globals (`global $x`, `$GLOBALS['x']`) */
	public array $onlyGlobals = [];

	/**
	 * @var array<int, ByName> by position, the reads by name: what reads, the expressions giving the names (none:
	 *     it reads any), the only variables it may concern, whether only one holding an array, whether it reads a global
	 *     and not the scope it stands in, the names assigned on every path before it
	 */
	public array $dynamicReads = [];

	/** @var array<string, true> the globals the file reads where it runs in a function */
	public array $globals = [];

	/** @var array<int, ByName> as `$dynamicReads`, those of a global where it runs in a function */
	public array $dynamicGlobals = [];

	/** @var bool whether it or a function-like in it reaches a variable by a name the parse does not know */
	public bool $reachesAny = false;

	/** @var array<string, string> the kind (`Typing\ReadNames`) of each expression giving the names of a read by name, by its key */
	public array $nameExpressions = [];

	/** @var array<int, true> the positions of the top-level reads that see only what writes naming the variable gave it */
	public array $settled = [];

	/** @var array<string, true> the names whose value on entry may reach a read at the top level, reads by name aside */
	public array $readFirst = [];

	/** @var array<string, true> the names a write of the top level leaves defined, arguments by reference aside */
	public array $defined = [];

	/**
	 * @var array<int, Origins> by position, what may have defined the variable of each top-level read: whether only an
	 *     unset() may leave it undefined there, whether a write naming and defining it may be the last, and the
	 *     positions of the writes by name (extract(), $$name, eval), the arguments and the includes that may be
	 */
	public array $readOrigins = [];

	/** @var list<Origins> those of the variables at the includes, each once */
	public array $distinctOrigins = [];

	/**
	 * @var array<int, array<string, int>> by the position of each top-level include, per variable the index of its
	 *     origins in `$distinctOrigins`; '' for the others
	 */
	public array $includeOrigins = [];

	/** @var array<int, array<string, true>> by the position of each top-level include, the names assigned on every path before it */
	public array $assignedBefore = [];

}
