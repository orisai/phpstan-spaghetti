<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Typing;

/**
 * @internal
 */
final class Seed
{

	public const Enter = 'enter';

	public const EnterMaybe = 'enterMaybe';

	public const Leave = 'leave';

	public const LeaveMaybe = 'leaveMaybe';

	public const LeaveFlags = 'leaveFlags';

	public const End = 'end';

	public const Defaulted = 'defaulted';

	/** After a statement that may define variables by name. */
	public const Named = 'named';

	/** Where a flag of the scope is false: the start of a function, an unset() of `$argc` or `$argv`. */
	public const Reset = 'reset';

	/** Before an include statement: what the header of the included file says it throws. */
	public const Throws = 'throws';

	public const Included = 'included';

	public const Optional = 'optional';

	public const Entered = 'entered';

	/**
	 * @phpstan-pure
	 *
	 * @codeCoverageIgnore only PHPStan types it, through a synthetic call
	 */
	public static function included(string $file): bool
	{
		return $file !== '';
	}

	/**
	 * @phpstan-pure
	 *
	 * @codeCoverageIgnore only PHPStan types it, through a synthetic call
	 */
	public static function optional(string $name): bool
	{
		return $name !== '';
	}

	/**
	 * @param mixed $value
	 *
	 * @phpstan-pure
	 *
	 * @codeCoverageIgnore only PHPStan types it, through a synthetic call
	 */
	public static function entered($value): bool
	{
		return $value !== null;
	}

}
