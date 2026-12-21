<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Seam\Effects;

/**
 * Names: every variable the top level of a file mentions. Forwarded: those whose value on entry may matter, what flows
 * into the file (all of them for what reads by name). Values: the variables whose value on entry the file may read, at
 * its top level or where it sees it (closure use, global).
 */
final class ReadVariables
{

	/** @var array<string, true> */
	public array $names = [];

	/** @var array<string, true> the names without those assigned on every path before any read, the end and a return */
	public array $forwarded = [];

	public bool $all = false;

	/** @var array<string, true> */
	public array $values = [];

	public bool $valuesAll = false;

	/** @var array<int, array<string, true>> by the position of each top-level include, the names assigned on every path before it */
	public array $assignedBefore = [];

}
