<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Typing;

use PhpParser\Node\Identifier;
use PhpParser\Node\Stmt\TraitUseAdaptation\Alias;

/**
 * A marker. It is a statement class every PHP-Parser printer and PHPStan know, which prints as `_ as;`, which no
 * statement handler of PHPStan claims outside a trait use (so SeedStatementHandler gets it), and which PHPStan's
 * PHPDoc name scope does not count as the first statement of a file.
 *
 * @internal
 */
final class SeedStatement extends Alias
{

	/** @var Seed::Enter|Seed::EnterMaybe|Seed::Leave|Seed::LeaveMaybe|Seed::LeaveFlags|Seed::End|Seed::Wrote|Seed::Defaulted */
	public string $seed;

	/**
	 * @param Seed::Enter|Seed::EnterMaybe|Seed::Leave|Seed::LeaveMaybe|Seed::LeaveFlags|Seed::End|Seed::Wrote|Seed::Defaulted $seed
	 * @param array<string, mixed> $attributes
	 */
	public function __construct(string $seed, array $attributes = [])
	{
		$this->seed = $seed;
		parent::__construct(null, new Identifier('_', $attributes), null, null, $attributes);
	}

}
