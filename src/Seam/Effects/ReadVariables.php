<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Seam\Effects;

/**
 * Names: every variable the top level of a file mentions, what flows into it (all of them for what reads by name).
 * Values: the variables whose value the file may read, at its top level or where it sees it (closure use, global).
 */
final class ReadVariables
{

	/** @var array<string, true> */
	public array $names = [];

	public bool $all = false;

	/** @var array<string, true> */
	public array $values = [];

	public bool $valuesAll = false;

}
