<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Seam\Effects;

/**
 * The variables the top level of a file writes (the targets of writes and by-reference bindings) and those it may write:
 * besides, every argument of a call, which may be passed by reference; all of them where the file writes by name.
 */
final class WrittenVariables
{

	/** @var array<string, true> */
	public array $names = [];

	/** @var array<string, true> */
	public array $arguments = [];

	/** @var array<string, true> */
	public array $unset = [];

	/** @var array<string, array<int, true>> the lines of the targets */
	public array $lines = [];

	/** @var array<int, true> */
	public array $includeLines = [];

	public bool $all = false;

	/** @var array<string, bool> whether a name's first mention is not a write target */
	public array $firstMentions = [];

	/**
	 * @return array<string, true>
	 */
	public function readFirst(): array
	{
		$names = [];
		foreach ($this->firstMentions as $name => $read) {
			if ($read) {
				$names[$name] = true;
			}
		}

		return $names;
	}

	/**
	 * @return array<string, true>|null
	 */
	public function mayWrite(): ?array
	{
		return $this->all ? null : $this->names + $this->arguments;
	}

}
