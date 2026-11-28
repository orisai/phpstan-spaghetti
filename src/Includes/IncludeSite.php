<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Includes;

use PhpParser\Node\Expr\Include_;

final class IncludeSite
{

	public string $file;

	public int $line;

	public int $position;

	public int $type;

	public bool $inFunction;

	public bool $inLoop;

	/** @var list<string>|null */
	public ?array $targets;

	/**
	 * @param list<string>|null $targets
	 */
	public function __construct(
		string $file,
		int $line,
		int $type,
		bool $inFunction,
		bool $inLoop,
		?array $targets,
		int $position
	)
	{
		$this->position = $position;
		$this->inLoop = $inLoop;
		$this->file = $file;
		$this->line = $line;
		$this->type = $type;
		$this->inFunction = $inFunction;
		$this->targets = $targets;
	}

	public function isOnce(): bool
	{
		return $this->type === Include_::TYPE_INCLUDE_ONCE || $this->type === Include_::TYPE_REQUIRE_ONCE;
	}

}
