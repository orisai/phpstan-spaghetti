<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Spike\StmtHandler;

use PhpParser\Node\Expr\Include_;
use PhpParser\Node\Stmt;

final class SeedStatement extends Stmt
{

	public ?Include_ $include;

	/**
	 * @param array<string, mixed> $attributes
	 */
	public function __construct(?Include_ $include, array $attributes = [])
	{
		$this->include = $include;
		parent::__construct($attributes);
	}

	public function getSubNodeNames(): array
	{
		return [];
	}

	public function getType(): string
	{
		return 'Orisai_SeedStatement';
	}

}
