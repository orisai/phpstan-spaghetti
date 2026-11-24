<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Typing;

use PhpParser\Node\Stmt;

/**
 * @internal
 */
final class SeedStatement extends Stmt
{

	/** @var Seed::Enter|Seed::EnterMaybe|Seed::Leave|Seed::LeaveMaybe|Seed::LeaveFlags|Seed::End */
	public string $method;

	/**
	 * @param Seed::Enter|Seed::EnterMaybe|Seed::Leave|Seed::LeaveMaybe|Seed::LeaveFlags|Seed::End $method
	 * @param array<string, mixed> $attributes
	 */
	public function __construct(string $method, array $attributes = [])
	{
		$this->method = $method;
		parent::__construct($attributes);
	}

	public function getSubNodeNames(): array
	{
		return [];
	}

	public function getType(): string
	{
		return 'OriPhpstan_Spaghetti_SeedStatement';
	}

}
