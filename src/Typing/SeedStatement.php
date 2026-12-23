<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Typing;

use PhpParser\Node\Identifier;
use PhpParser\Node\Stmt\TraitUseAdaptation\Alias;

/**
 * A marker: a statement class every PHP-Parser printer and PHPStan know (it prints as `_ as;`), handled by
 * SeedStatementHandler.
 *
 * @internal
 */
final class SeedStatement extends Alias
{

	/** @var Seed::Enter|Seed::EnterMaybe|Seed::Leave|Seed::LeaveMaybe|Seed::LeaveFlags|Seed::End|Seed::Defaulted|Seed::Named|Seed::Reset */
	public string $seed;

	/**
	 * @param Seed::Enter|Seed::EnterMaybe|Seed::Leave|Seed::LeaveMaybe|Seed::LeaveFlags|Seed::End|Seed::Defaulted|Seed::Named|Seed::Reset $seed
	 * @param array<string, mixed> $attributes
	 */
	public function __construct(string $seed, array $attributes = [])
	{
		$this->seed = $seed;
		parent::__construct(null, new Identifier('_', $attributes), null, null, $attributes);
	}

}
